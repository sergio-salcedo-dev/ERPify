<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Closure;
use DateTimeImmutable;
use Erpify\Iam\Identity\Application\AlertOtherAdministratorsBestEffort;
use Erpify\Iam\Identity\Application\DisableTotpFactor;
use Erpify\Iam\Identity\Application\ProveCurrentPassword;
use Erpify\Iam\Identity\Application\SendSecondStepNoticeEmailBestEffort;
use Erpify\Iam\Identity\Application\TotpSecretVault;
use Erpify\Iam\Identity\Application\UntoldSecondStepFacts;
use Erpify\Iam\Identity\Domain\Entity\TotpFactor;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\Exception\InvalidCurrentPassword;
use Erpify\Iam\Identity\Domain\Exception\InvalidSecondFactorCode;
use Erpify\Iam\Identity\Domain\Exception\SecondFactorNotEnrolled;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Identity\Domain\Repository\AdministratorAddressBook;
use Erpify\Iam\Identity\Infrastructure\Security\CrockfordRecoveryCodeAlgorithm;
use Erpify\Iam\Identity\Infrastructure\Security\Rfc6238TotpAlgorithm;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Crypto\Application\Keystore;
use Erpify\Shared\Crypto\Domain\DestroyReason;
use Erpify\Shared\Crypto\Domain\EncryptionScopeId;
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
use Psr\Log\NullLogger;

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
    private const string NOW = '2041-03-07T10:15:20+00:00';

    private const string PASSWORD = 'the-current-password';

    private const string SECRET = 'twenty-bytes-secret!';

    private const string KEK = '0123456789abcdef0123456789abcdef';

    private const string OTHER_ADMIN_ID = '0190f500-0000-7000-8000-0000000000a9';

    private const string OTHER_ADMIN_EMAIL = 'other-admin@erpify.test';

    private InMemoryKeystore $keystore;

    private TotpSecretVault $vault;

    private RecordingAuditLogger $audit;

    private InlineTransactionManager $transactions;

    private RecordingSecondStepNoticeEmailSender $emails;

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
     * A recovery code that lifts a lock nobody was told about, and then proves the disable, would retire the
     * administrators' alert with the row: for an `ADMIN` the disable sends it after the commit, as the tick would have.
     */
    #[Test]
    public function anAdministratorsLockLiftedByTheCodeThatDisablesIsAlertedToTheOtherAdministrators(): void
    {
        [$factors, $code] = $this->lockedFactorAndARecoveryCode();
        $owner = UserMother::create(password: HashedPassword::fromHash(self::PASSWORD), roles: [Role::ADMIN]);

        $this->useCase($factors, users: new InMemoryUserRepository($owner))
            ->disable(UserMother::DEFAULT_ID, $this->password(true), $code)
        ;

        $this->assertSame(
            ['disabled ' . UserMother::DEFAULT_EMAIL, 'alert ' . self::OTHER_ADMIN_EMAIL],
            $this->emails->sent,
            'the owner is told by the disable notice, every other active administrator by the alert',
        );
        $this->assertSame(
            [true],
            \array_map(static fn (UntoldSecondStepFacts $facts): bool => $facts->lockUntold, $this->emails->untold),
        );
    }

    /**
     * The disable has committed when the alert is read: an address book that cannot be read is reported, never thrown,
     * so the disable does not answer 500 after it happened.
     */
    #[Test]
    public function anUnreadableAddressBookNeverFailsTheCommittedDisable(): void
    {
        [$factors, $code] = $this->lockedFactorAndARecoveryCode();
        $owner = UserMother::create(password: HashedPassword::fromHash(self::PASSWORD), roles: [Role::ADMIN]);

        $users = new InMemoryUserRepository($owner);

        $this->useCase($factors, users: $users, addresses: new UnreadableAdministratorAddressBook())
            ->disable(UserMother::DEFAULT_ID, $this->password(true), $code)
        ;

        $this->assertSame(['disabled ' . UserMother::DEFAULT_EMAIL], $this->emails->sent);
        $this->assertFalse($factors->hasEnabledFactor(UserMother::DEFAULT_ID));
    }

    #[Test]
    public function aMembersLockLiftedByTheCodeThatDisablesIsToldToItsOwnerAlone(): void
    {
        [$factors, $code] = $this->lockedFactorAndARecoveryCode();

        $this->useCase($factors)->disable(UserMother::DEFAULT_ID, $this->password(true), $code);

        $this->assertSame(['disabled ' . UserMother::DEFAULT_EMAIL], $this->emails->sent);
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

    private function useCase(
        InMemoryTotpFactorRepository $factors,
        ?Keystore $keystore = null,
        ?InMemoryUserRepository $users = null,
        ?ProveCurrentPassword $proof = null,
        ?AdministratorAddressBook $addresses = null,
    ): DisableTotpFactor {
        $notices = new SendSecondStepNoticeEmailBestEffort($this->emails, new NullLogger());

        return new DisableTotpFactor(
            $users ?? new InMemoryUserRepository($this->identity()),
            $factors,
            $proof ?? SecondStepDoubles::proveCurrentPassword($factors, $this->vault),
            $keystore ?? $this->keystore,
            $this->audit,
            $notices,
            new AlertOtherAdministratorsBestEffort(
                $addresses ?? new FixedSecondStepNoticeDirectory([], [
                    UserMother::DEFAULT_ID => UserMother::DEFAULT_EMAIL,
                    self::OTHER_ADMIN_ID => self::OTHER_ADMIN_EMAIL,
                ]),
                $notices,
                new NullLogger(),
            ),
            $this->transactions,
        );
    }

    /**
     * An enabled factor holding recovery codes and hard-locked, and one of its recovery codes.
     *
     * @return array{InMemoryTotpFactorRepository, string}
     */
    private function lockedFactorAndARecoveryCode(): array
    {
        $factor = $this->enabledFactor();
        $issued = (new CrockfordRecoveryCodeAlgorithm())->issue(self::SECRET);
        $factor->replaceRecoveryCodes($issued->digests, $this->now());

        for ($refusal = 0; $refusal < TotpFactor::MAX_FAILED_CODES; ++$refusal) {
            $factor->recordRefusedCode($this->now());
        }

        return [new InMemoryTotpFactorRepository($factor), $issued->codes[0] ?? ''];
    }

    private function enabledFactor(): TotpFactor
    {
        $factor = TotpFactorMother::pendingFor(
            sealedSecret: $this->vault->seal(TotpFactorMother::DEFAULT_SCOPE_ID, UserMother::DEFAULT_ID, self::SECRET),
        );
        $factor->enable($this->step() - 5, $this->now());

        return $factor;
    }

    /**
     * @return Closure(HashedPassword): bool
     */
    private function password(bool $correct): Closure
    {
        return static fn (HashedPassword $stored): bool => $correct && self::PASSWORD === $stored->toString();
    }

    private function identity(): User
    {
        return UserMother::create(password: HashedPassword::fromHash(self::PASSWORD));
    }

    private function scope(): EncryptionScopeId
    {
        return TotpSecretVault::scopeOf(TotpFactorMother::DEFAULT_SCOPE_ID);
    }

    private function currentCode(): string
    {
        return (new Rfc6238TotpAlgorithm())->codeAt(self::SECRET, $this->step());
    }

    private function wrongCode(): string
    {
        $algorithm = new Rfc6238TotpAlgorithm();
        $window = [
            $algorithm->codeAt(self::SECRET, $this->step() - 1),
            $algorithm->codeAt(self::SECRET, $this->step()),
            $algorithm->codeAt(self::SECRET, $this->step() + 1),
        ];

        return \in_array('000000', $window, true) ? '111111' : '000000';
    }

    private function step(): int
    {
        return \intdiv($this->now()->getTimestamp(), Rfc6238TotpAlgorithm::PERIOD_SECONDS);
    }

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::NOW);
    }
}
