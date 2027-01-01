<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Erpify\Iam\Identity\Application\DisableTotpFactor;
use Erpify\Iam\Identity\Application\TotpSecretVault;
use Erpify\Iam\Identity\Application\UntoldSecondStepFacts;
use Erpify\Iam\Identity\Domain\Entity\TotpFactor;
use Erpify\Iam\Identity\Domain\Exception\InvalidCurrentPassword;
use Erpify\Iam\Identity\Domain\Exception\InvalidSecondFactorCode;
use Erpify\Iam\Identity\Domain\Exception\SecondFactorNotEnrolled;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Identity\Infrastructure\Security\CrockfordRecoveryCodeAlgorithm;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Crypto\Domain\DestroyReason;
use Erpify\Shared\Crypto\Infrastructure\ScopeKeyring;
use Erpify\Shared\Crypto\Infrastructure\SodiumEnvelopeEncryptor;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\TotpFactorMother;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\RecordingAuditLogger;
use Erpify\Tests\Unit\Shared\Crypto\InMemoryKeystore;
use Erpify\Tests\Unit\Shared\Persistence\Double\LockOrderJournal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Disabling the factor: the password first, then a code of the factor (an app or a recovery code); then, in one unit,
 * the identity row and the factor row locked in that order, the row deleted, its key tombstoned `credential-retired`
 * and the act recorded. A refused re-proof deletes nothing, and a proven password over no enabled factor is told so.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the real verifier, algorithms, envelope, keystore and doubles
 */
#[CoversClass(DisableTotpFactor::class)]
#[CoversClass(UntoldSecondStepFacts::class)]
final class DisableTotpFactorTest extends TestCase
{
    use DrivesTheTotpDisable;

    protected function setUp(): void
    {
        parent::setUp();
        SystemClock::set(FixedClock::at(self::NOW));
        $this->keystore = new InMemoryKeystore();
        $this->vault = new TotpSecretVault(new SodiumEnvelopeEncryptor(new ScopeKeyring($this->keystore, self::KEK)));
        $this->audit = new RecordingAuditLogger();
        $this->transactions = new InlineTransactionManager();
        $this->emails = new RecordingSecondStepNoticeEmailSender();
    }

    /**
     * The owner is told after the commit, and the notice carries what the deleted row still owed: here the use of the
     * very recovery code that proved the disable, and the refusals it cleared on its way.
     */
    #[Test]
    public function theOwnerIsToldAfterTheCommitWithWhatTheRowStillOwed(): void
    {
        $factor = $this->enabledFactor();
        $issued = (new CrockfordRecoveryCodeAlgorithm())->issue(self::SECRET);
        $factor->replaceRecoveryCodes($issued->digests, $this->now());

        for ($refusal = 0; $refusal < TotpFactor::CLEARED_FAILURES_NOTICE_THRESHOLD; ++$refusal) {
            $factor->recordRefusedCode($this->now());
        }

        $committedFirst = [];
        $this->emails->onSend = function () use (&$committedFirst): void {
            $committedFirst[] = $this->transactions->committed && !$this->transactions->inside;
        };

        $this->useCase(new InMemoryTotpFactorRepository($factor))
            ->disable(UserMother::DEFAULT_ID, $this->password(true), $issued->codes[0] ?? '')
        ;

        $this->assertSame(['disabled ' . UserMother::DEFAULT_EMAIL], $this->emails->sent);
        $this->assertSame([UserMother::DEFAULT_ID], \array_column($this->emails->recipients, 'userId'));
        $this->assertSame([true], $committedFirst, 'the notice leaves after the commit, never inside it');
        $this->assertSame(
            [[1, TotpFactor::CLEARED_FAILURES_NOTICE_THRESHOLD, false]],
            \array_map(
                static fn (UntoldSecondStepFacts $facts): array => [
                    $facts->recoveryCodesUsed,
                    $facts->clearedFailures,
                    $facts->lockUntold,
                ],
                $this->emails->untold,
            ),
        );
    }

    /**
     * Fails when the row or its key goes outside the transaction that records the act: both must commit together.
     */
    #[Test]
    public function theRowAndItsKeyGoInsideTheUnitOfWork(): void
    {
        $factors = new InMemoryTotpFactorRepository($this->enabledFactor());
        $factors->transactionWitness = $this->transactions;

        $keystore = new TransactionWitnessingKeystore($this->keystore, $this->transactions);

        $this->useCase($factors, $keystore)
            ->disable(UserMother::DEFAULT_ID, $this->password(true), $this->currentCode())
        ;

        $this->assertSame([true], $factors->removedInside, 'the row was removed outside the transaction');
        $this->assertSame([true], $keystore->destroyedInside, 'the key was destroyed outside the transaction');
    }

    #[Test]
    public function theRightPasswordThenAnAppCodeDeleteTheFactorAndRetireItsKey(): void
    {
        $factors = new InMemoryTotpFactorRepository($this->enabledFactor());

        $this->useCase($factors)->disable(UserMother::DEFAULT_ID, $this->password(true), $this->currentCode());

        $this->assertNull($factors->findByUserIdForUpdate(UserMother::DEFAULT_ID));
        $this->assertSame(DestroyReason::CredentialRetired, $this->keystore->reasonFor($this->scope()));
        $this->assertSame(['SECOND_FACTOR_DISABLED'], \array_column($this->audit->records, 'action'));
        $this->assertSame([[]], \array_column($this->audit->records, 'metadata'));
    }

    #[Test]
    public function aRecoveryCodeDisablesALockedFactor(): void
    {
        $factor = $this->enabledFactor();
        $issued = (new CrockfordRecoveryCodeAlgorithm())->issue(self::SECRET);
        $factor->replaceRecoveryCodes($issued->digests, $this->now());

        for ($refusal = 0; $refusal < TotpFactor::MAX_FAILED_CODES; ++$refusal) {
            $factor->recordRefusedCode($this->now());
        }

        $factors = new InMemoryTotpFactorRepository($factor);

        $this->useCase($factors)->disable(UserMother::DEFAULT_ID, $this->password(true), $issued->codes[2] ?? '');

        $this->assertNull($factors->findByUserIdForUpdate(UserMother::DEFAULT_ID));
    }

    #[Test]
    public function aWrongPasswordIsRefusedBeforeTheCodeAndDeletesNothing(): void
    {
        $factor = $this->enabledFactor();
        $factors = new InMemoryTotpFactorRepository($factor);

        try {
            $this->useCase($factors)->disable(UserMother::DEFAULT_ID, $this->password(false), '000000');
            $this->fail('A wrong password must be refused.');
        } catch (InvalidCurrentPassword) {
            $this->assertSame(0, $factor->failedCodeAttempts(), 'the code was never evaluated');
            $this->assertSame([], $factors->removed);
            $this->assertNull($this->keystore->reasonFor($this->scope()));
        }
    }

    #[Test]
    public function aRefusedCodeIsCountedAndDeletesNothing(): void
    {
        $factor = $this->enabledFactor();
        $factors = new InMemoryTotpFactorRepository($factor);

        try {
            $this->useCase($factors)->disable(UserMother::DEFAULT_ID, $this->password(true), $this->wrongCode());
            $this->fail('A refused code must be refused.');
        } catch (InvalidSecondFactorCode) {
            $this->assertSame(1, $factor->failedCodeAttempts());
            $this->assertSame([], $factors->removed);
        }
    }

    #[Test]
    public function aProvenPasswordOverNoEnabledFactorIsToldThereIsNone(): void
    {
        $factors = new InMemoryTotpFactorRepository(TotpFactorMother::pendingFor());

        $this->expectException(SecondFactorNotEnrolled::class);

        $this->useCase($factors)->disable(UserMother::DEFAULT_ID, $this->password(true), '123456');
    }

    #[Test]
    public function theIdentityRowIsLockedBeforeTheFactorRow(): void
    {
        $journal = new LockOrderJournal();
        $users = new InMemoryUserRepository($this->identity());
        $users->lockOrderJournal = $journal;

        $factors = new InMemoryTotpFactorRepository($this->enabledFactor());
        $factors->lockOrderJournal = $journal;

        $proof = SecondStepDoubles::proveCurrentPassword($factors, $this->vault, $users);

        $this->useCase($factors, users: $users, proof: $proof)
            ->disable(UserMother::DEFAULT_ID, $this->password(true), $this->currentCode())
        ;

        // Two units in sequence, never nested: the second step's, then the disable's, each user then factor.
        $this->assertSame(
            [
                LockOrderJournal::IDENTITY_USER,
                LockOrderJournal::TOTP_FACTOR,
                LockOrderJournal::IDENTITY_USER,
                LockOrderJournal::TOTP_FACTOR,
            ],
            $journal->crossTableOrder(),
        );
    }

    /**
     * The proof comes before the locks, so the operator securing the account, or the owner changing the password, can
     * land in between. What was proven then is no longer the password, and the act has to lose.
     */
    #[Test]
    public function aPasswordReplacedSinceItWasProvenDisablesNothing(): void
    {
        $factors = new InMemoryTotpFactorRepository($this->enabledFactor());
        $user = $this->identity();
        $users = new InMemoryUserRepository($user);
        $users->onFindByIdForUpdate = static function () use ($user): void {
            $user->invalidatePassword(HashedPassword::fromHash('nobody knows it'));
        };

        $this->expectException(InvalidCurrentPassword::class);

        try {
            $this->useCase($factors, users: $users)
                ->disable(UserMother::DEFAULT_ID, $this->password(true), $this->currentCode())
            ;
        } finally {
            $this->assertSame([], $factors->removed);
        }
    }
}
