<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use DateTimeImmutable;
use Erpify\Iam\Identity\Application\AccountActPolicy;
use Erpify\Iam\Identity\Application\LockedFactorConfirmation;
use Erpify\Iam\Identity\Application\ResetSecondFactor;
use Erpify\Iam\Identity\Application\SendSecondStepNoticeEmailBestEffort;
use Erpify\Iam\Identity\Application\TotpSecretVault;
use Erpify\Iam\Identity\Application\UntoldSecondStepFacts;
use Erpify\Iam\Identity\Domain\Entity\TotpFactor;
use Erpify\Iam\Identity\Domain\Exception\AccountNotManageable;
use Erpify\Iam\Identity\Domain\Exception\AdministrationNoLongerHeld;
use Erpify\Iam\Identity\Domain\Exception\LockedFactorResetUnconfirmed;
use Erpify\Iam\Identity\Domain\Exception\SecondFactorNotEnrolled;
use Erpify\Iam\Identity\Domain\Exception\SelfSecondFactorResetForbidden;
use Erpify\Iam\Identity\Domain\Exception\UserNotFound;
use Erpify\Iam\Session\Application\RevokeAllSessions;
use Erpify\Organization\Membership\Application\FindMembershipStanding;
use Erpify\Shared\Audit\Domain\ActorContext;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Crypto\Application\Keystore;
use Erpify\Shared\Crypto\Domain\DestroyReason;
use Erpify\Shared\Crypto\Domain\EncryptionScopeId;
use Erpify\Shared\Uuid\Domain\InvalidUuidException;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\TotpFactorMother;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use Erpify\Tests\Unit\Iam\Session\Application\InMemorySessionRepository;
use Erpify\Tests\Unit\Iam\Session\Application\RecordingSessionSubjectLock;
use Erpify\Tests\Unit\Iam\Session\Domain\Entity\Mother\SessionMother;
use Erpify\Tests\Unit\Organization\Membership\Application\InMemoryMembershipRepository;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\FixedActorContextFactory;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\RecordingAuditLogger;
use Erpify\Tests\Unit\Shared\Crypto\InMemoryKeystore;
use Erpify\Tests\Unit\Shared\Persistence\Double\LockOrderJournal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * The administrative reset of another identity's second factor: refused against oneself before any transaction; then,
 * in one unit, the organization, the identity row, the factor row and the sessions locked in that order, the row
 * deleted, its key tombstoned `credential-retired`, every session revoked and the act recorded — and, for an
 * administrator account, the other administrators' alert owed; after the commit the owner is told.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the real session revocation and the doubles of every port
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") one test per outcome of the act
 */
#[CoversClass(ResetSecondFactor::class)]
final class ResetSecondFactorTest extends TestCase
{
    private const string NOW = '2041-03-07T10:15:20+00:00';

    private const string ACTOR_ID = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a66';

    private InMemoryKeystore $keystore;

    private RecordingAuditLogger $audit;

    private InlineTransactionManager $transactions;

    private InlineTransactionManager $revocationTransactions;

    private InMemorySessionRepository $sessions;

    private RecordingSecondStepNoticeEmailSender $emails;

    protected function setUp(): void
    {
        parent::setUp();
        SystemClock::set(FixedClock::at(self::NOW));
        $this->keystore = new InMemoryKeystore();
        $this->audit = new RecordingAuditLogger();
        $this->transactions = new InlineTransactionManager();
        $this->revocationTransactions = new InlineTransactionManager();
        $this->sessions = new InMemorySessionRepository(SessionMother::active(userId: UserMother::DEFAULT_ID));
        $this->emails = new RecordingSecondStepNoticeEmailSender();
    }

    #[Test]
    public function anotherAdministratorsResetDeletesTheFactorRetiresItsKeyAndEndsEverySession(): void
    {
        $factors = new InMemoryTotpFactorRepository(TotpFactorMother::enabledFor());

        $this->useCase($factors)->run(UserMother::DEFAULT_ID);

        $this->assertSame([], $factors->saved);
        $this->assertCount(1, $factors->removed);
        $this->assertFalse($factors->hasEnabledFactor(UserMother::DEFAULT_ID));
        $this->assertSame(DestroyReason::CredentialRetired, $this->keystore->reasonFor($this->scope()));
        $this->assertSame(0, $this->activeSessions(), 'every session of the identity is revoked');
        $this->assertSame(['SECOND_FACTOR_RESET'], \array_column($this->audit->records, 'action'));
        $this->assertSame([[]], \array_column($this->audit->records, 'metadata'), 'nothing but the act is recorded');
        $this->assertSame(['reset ' . UserMother::DEFAULT_EMAIL], $this->emails->sent, 'no administrator alerted');
        $this->assertSame([UserMother::DEFAULT_ID], \array_column($this->emails->recipients, 'userId'));
    }

    /**
     * Fails when the row, its key or the sessions go outside the transaction that records the act: all three commit
     * together, or the reset did not happen.
     */
    #[Test]
    public function theRowItsKeyAndTheSessionsGoInsideTheUnitOfWork(): void
    {
        $factors = new InMemoryTotpFactorRepository(TotpFactorMother::enabledFor());
        $factors->transactionWitness = $this->transactions;

        $keystore = new TransactionWitnessingKeystore($this->keystore, $this->transactions);

        $revokedInside = [];
        $this->sessions->onRevokeAll = function () use (&$revokedInside): void {
            $revokedInside[] = $this->transactions->inside;
        };

        $this->useCase($factors, $keystore)->run(UserMother::DEFAULT_ID);

        $this->assertSame([true], $factors->removedInside, 'the row was removed outside the transaction');
        $this->assertSame([true], $keystore->destroyedInside, 'the key was destroyed outside the transaction');
        $this->assertSame([true], $revokedInside, 'the sessions were revoked outside the transaction');
    }

    #[Test]
    public function theOrganizationThenTheIdentityThenTheFactorThenTheSessionsAreLocked(): void
    {
        $journal = new LockOrderJournal();
        $users = new InMemoryUserRepository(UserMother::create());
        $users->lockOrderJournal = $journal;

        $factors = new InMemoryTotpFactorRepository(TotpFactorMother::enabledFor());
        $factors->lockOrderJournal = $journal;

        $this->sessions->lockOrderJournal = $journal;

        $this->useCase(
            $factors,
            users: $users,
            accountActs: AccountActs::onAPersonOfNoOtherOrganization($journal),
        )->run(UserMother::DEFAULT_ID);

        $this->assertSame(
            [
                LockOrderJournal::ORGANIZATION,
                LockOrderJournal::IDENTITY_USER,
                LockOrderJournal::TOTP_FACTOR,
                LockOrderJournal::IAM_SESSION,
            ],
            $journal->crossTableOrder(),
        );
    }

    /**
     * Refused from the trusted actor, whatever the casing of the id the caller spelled, before anything is locked:
     * the factor, its key and the sessions are untouched and no act is recorded.
     */
    #[Test]
    public function aSelfResetIsRefusedBeforeTheTransaction(): void
    {
        $factors = new InMemoryTotpFactorRepository(TotpFactorMother::enabledFor());

        try {
            $this->useCase($factors, actor: ActorContext::forUser(UserMother::DEFAULT_ID))
                ->run(\strtoupper(UserMother::DEFAULT_ID))
            ;
            $this->fail('A self-reset must be refused.');
        } catch (SelfSecondFactorResetForbidden $selfSecondFactorResetForbidden) {
            $this->assertSame('self-second-factor-reset-forbidden', $selfSecondFactorResetForbidden->type());
            $this->assertFalse($this->transactions->committed, 'no transaction was opened');
            $this->assertSame([], $factors->removed);
            $this->assertNull($this->keystore->reasonFor($this->scope()));
            $this->assertSame(1, $this->activeSessions());
            $this->assertSame([], $this->audit->records);
            $this->assertSame([], $this->emails->sent);
        }
    }

    /**
     * A pending enrolment gates nothing and closes by itself, so there is nothing to reset: the answer the disable
     * gives, and nothing is deleted, revoked, recorded or mailed.
     */
    #[Test]
    public function aPendingFactorIsNoReset(): void
    {
        $factors = new InMemoryTotpFactorRepository(TotpFactorMother::pendingFor());

        try {
            $this->useCase($factors)->run(UserMother::DEFAULT_ID);
            $this->fail('A pending factor must not be reset.');
        } catch (SecondFactorNotEnrolled) {
            $this->assertSame([], $factors->removed);
            $this->assertSame(1, $this->activeSessions());
            $this->assertSame([], $this->audit->records);
            $this->assertSame([], $this->emails->sent);
        }
    }

    #[Test]
    public function anIdentityWithoutAFactorIsNoReset(): void
    {
        $this->expectException(SecondFactorNotEnrolled::class);

        $this->useCase(new InMemoryTotpFactorRepository())->run(UserMother::DEFAULT_ID);
    }

    /**
     * Decided while the identity row is held and before the factor is read, so the answer says nothing of the factor.
     */
    #[Test]
    public function aPersonOfAnotherOrganizationTooIsNotTheirsToReset(): void
    {
        $journal = new LockOrderJournal();
        $users = new InMemoryUserRepository(UserMother::create());
        $users->lockOrderJournal = $journal;

        $factors = new InMemoryTotpFactorRepository(TotpFactorMother::enabledFor());
        $factors->lockOrderJournal = $journal;

        try {
            $this->useCase(
                $factors,
                users: $users,
                accountActs: AccountActs::onAPersonOfAnotherOrganizationToo(UserMother::DEFAULT_ID),
            )->run(UserMother::DEFAULT_ID);
            $this->fail("Another organization's member must not be reset.");
        } catch (AccountNotManageable) {
            $this->assertSame([LockOrderJournal::IDENTITY_USER], $journal->crossTableOrder());
            $this->assertSame([], $factors->removed);
            $this->assertSame(1, $this->activeSessions());
            $this->assertSame([], $this->audit->records);
            $this->assertSame([], $this->emails->sent);
        }
    }

    #[Test]
    public function whoeverStoppedAdministeringResetsNobody(): void
    {
        $factors = new InMemoryTotpFactorRepository(TotpFactorMother::enabledFor());

        try {
            $this->useCase($factors, accountActs: AccountActs::byWhoeverStoppedAdministering())
                ->run(UserMother::DEFAULT_ID)
            ;
            $this->fail('Somebody who no longer administers reset a factor.');
        } catch (AdministrationNoLongerHeld) {
            $this->assertSame([], $factors->removed);
            $this->assertSame(1, $this->activeSessions());
            $this->assertSame([], $this->audit->records);
            $this->assertSame([], $this->emails->sent);
        }
    }

    #[Test]
    public function anAbsentIdentityIsNotFound(): void
    {
        $this->expectException(UserNotFound::class);

        $this->useCase(new InMemoryTotpFactorRepository(), users: new InMemoryUserRepository())
            ->run(UserMother::DEFAULT_ID)
        ;
    }

    #[Test]
    public function aMalformedIdIsRefusedBeforeAnythingIsRead(): void
    {
        $this->expectException(InvalidUuidException::class);

        $this->useCase(new InMemoryTotpFactorRepository())->run('not-a-uuid');
    }

    /**
     * A locked factor is reset only when the caller confirms it, and the refusal is decided under the factor's lock:
     * nothing is deleted, revoked, recorded or mailed, and the transaction is left as the refusal threw it.
     */
    #[Test]
    public function aLockedFactorIsNotResetWithoutAnExplicitConfirmation(): void
    {
        $journal = new LockOrderJournal();
        $factors = new InMemoryTotpFactorRepository($this->lockedFactor());
        $factors->lockOrderJournal = $journal;

        try {
            $this->useCase($factors)->run(UserMother::DEFAULT_ID);
            $this->fail('A locked factor must not be reset without a confirmation.');
        } catch (LockedFactorResetUnconfirmed $lockedFactorResetUnconfirmed) {
            $this->assertSame(
                'second-factor-locked-confirmation-required',
                $lockedFactorResetUnconfirmed->type(),
            );
            $this->assertSame([LockOrderJournal::TOTP_FACTOR], $journal->crossTableOrder(), 'decided under the lock');
            $this->assertSame([], $factors->removed);
            $this->assertNull($this->keystore->reasonFor($this->scope()));
            $this->assertSame(1, $this->activeSessions());
            $this->assertSame([], $this->audit->records);
            $this->assertSame([], $this->emails->sent);
        }
    }

    /**
     * Confirmed, a locked factor is reset like any other, and the owner is told after the commit — with the lock as a
     * fact of the reset itself, which is what makes the notice tell them to change the password now.
     */
    #[Test]
    public function aConfirmedResetOfALockedFactorTellsTheOwnerAfterTheCommit(): void
    {
        $committedFirst = [];
        $this->emails->onSend = function () use (&$committedFirst): void {
            $committedFirst[] = $this->transactions->committed && !$this->transactions->inside;
        };

        $factors = new InMemoryTotpFactorRepository($this->lockedFactor());

        $this->useCase($factors)->run(UserMother::DEFAULT_ID, LockedFactorConfirmation::Given);

        $this->assertFalse($factors->hasEnabledFactor(UserMother::DEFAULT_ID));
        $this->assertSame([true], $committedFirst, 'the notice leaves after the commit, never inside it');
        $this->assertSame(
            [[true, true]],
            \array_map(
                static fn (UntoldSecondStepFacts $facts): array => [$facts->lockUntold, $facts->lockedWhenDeleted],
                $this->emails->untold,
            ),
        );
    }

    /**
     * The confirmation changes nothing for a factor that is not locked: the reset tells the owner no lock.
     */
    #[Test]
    public function aConfirmationIsIgnoredForAFactorThatIsNotLocked(): void
    {
        $factors = new InMemoryTotpFactorRepository(TotpFactorMother::enabledFor());

        $this->useCase($factors)->run(UserMother::DEFAULT_ID, LockedFactorConfirmation::Given);

        $this->assertFalse($factors->hasEnabledFactor(UserMother::DEFAULT_ID));
        $this->assertSame(
            [false],
            \array_map(
                static fn (UntoldSecondStepFacts $facts): bool => $facts->lockedWhenDeleted,
                $this->emails->untold,
            ),
        );
    }

    /**
     * The console runs as `system`, which carries no id, so the self-target refusal can never meet it.
     */
    #[Test]
    public function theConsolesSystemActorResets(): void
    {
        $factors = new InMemoryTotpFactorRepository(TotpFactorMother::enabledFor());

        $this->useCase($factors, actor: ActorContext::system())->run(UserMother::DEFAULT_ID);

        $this->assertFalse($factors->hasEnabledFactor(UserMother::DEFAULT_ID));
        $this->assertSame(['SECOND_FACTOR_RESET'], \array_column($this->audit->records, 'action'));
    }

    #[Test]
    public function aMailerOutageDoesNotUndoTheCommittedReset(): void
    {
        $this->emails = new RecordingSecondStepNoticeEmailSender(new RuntimeException('mailer down'));
        $factors = new InMemoryTotpFactorRepository(TotpFactorMother::enabledFor());

        $this->useCase($factors)->run(UserMother::DEFAULT_ID);

        $this->assertFalse($factors->hasEnabledFactor(UserMother::DEFAULT_ID));
        $this->assertSame(DestroyReason::CredentialRetired, $this->keystore->reasonFor($this->scope()));
    }

    private function useCase(
        InMemoryTotpFactorRepository $factors,
        ?Keystore $keystore = null,
        ?InMemoryUserRepository $users = null,
        ?ActorContext $actor = null,
        ?AccountActPolicy $accountActs = null,
    ): ResetSecondFactor {
        return new ResetSecondFactor(
            $users ?? new InMemoryUserRepository(UserMother::create()),
            $factors,
            $keystore ?? $this->keystore,
            new RevokeAllSessions(
                $this->sessions,
                new RecordingEventBus(),
                $this->revocationTransactions,
                new FixedClock(SystemClock::now()),
                new RecordingSessionSubjectLock(),
            ),
            IdentityAudits::to($this->audit),
            new FixedActorContextFactory($actor ?? ActorContext::forUser(self::ACTOR_ID)),
            new InMemoryOwedAdministratorAlertRepository(),
            new SendSecondStepNoticeEmailBestEffort($this->emails, new NullLogger()),
            $accountActs ?? AccountActs::onAPersonOfNoOtherOrganization(),
            new FindMembershipStanding(new InMemoryMembershipRepository()),
            $this->transactions,
        );
    }

    private function lockedFactor(): TotpFactor
    {
        $factor = TotpFactorMother::enabledFor();

        for ($refusal = 0; $refusal < TotpFactor::MAX_FAILED_CODES; ++$refusal) {
            $factor->recordRefusedCode(new DateTimeImmutable(self::NOW));
        }

        return $factor;
    }

    private function activeSessions(): int
    {
        return \count($this->sessions->findByUserId(UserMother::DEFAULT_ID));
    }

    private function scope(): EncryptionScopeId
    {
        return TotpSecretVault::scopeOf(TotpFactorMother::DEFAULT_SCOPE_ID);
    }
}
