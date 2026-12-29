<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use DateTimeImmutable;
use Erpify\Iam\Identity\Application\EraseIdentitySubject;
use Erpify\Iam\Identity\Application\FulfilIdentityErasure;
use Erpify\Iam\Identity\Domain\Exception\AdministratorErasureRequiresDemotion;
use Erpify\Iam\Invitation\Application\PurgeUserInvitations;
use Erpify\Iam\Invitation\Domain\Entity\Invitation;
use Erpify\Iam\Session\Application\PurgeUserSessions;
use Erpify\Organization\Membership\Application\PurgeUserMembership;
use Erpify\Shared\Audit\Domain\ActorContext;
use Erpify\Shared\Audit\Infrastructure\Persistence\OrderedAuditSubjectTrailErasure;
use Erpify\Shared\Token\Domain\SingleUseToken;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\NoTenantContext;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\PasswordResetTokenMother;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\RecoverySecretMother;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\TotpFactorMother;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use Erpify\Tests\Unit\Iam\Invitation\Application\InMemoryInvitationRepository;
use Erpify\Tests\Unit\Iam\Session\Application\InMemorySessionRepository;
use Erpify\Tests\Unit\Organization\Membership\Application\InMemoryMembershipRepository;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\FixedActorContextFactory;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\RecordingAuditActorAnonymiser;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\RecordingAuditLogger;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\RecordingAuditResourceAnonymiser;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\RecordingAuditSubjectRowLock;
use Erpify\Tests\Unit\Shared\Crypto\InMemoryKeystore;
use Erpify\Tests\Unit\Shared\Event\Infrastructure\Double\RecordingEventStoreSubjectAnonymiser;
use Erpify\Tests\Unit\Shared\Persistence\Double\LockOrderJournal;
use Erpify\Tests\Unit\Shared\Privacy\Application\Double\RecordingPersonReferenceErasure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The order in which the erasure chain acquires its four row locks, kept apart from the behaviour tests of
 * either use case because it is one claim about both and a failure has to say so.
 *
 * The chain is the only path that reaches all four tables, and it is therefore the only path that can be
 * measured against the seven that reach two of them. Those seven already agree with each other:
 * {@see \Erpify\Iam\Invitation\Application\AcceptInvitation} and
 * {@see \Erpify\Iam\Invitation\Application\RevokeInvitation} take `iam_invitation` before `identity_user`;
 * {@see \Erpify\Iam\Identity\Application\RequestPasswordReset} and {@see CompletePasswordReset} take
 * `identity_user` before `identity_password_reset_token`;
 * {@see \Erpify\Iam\Identity\Application\MintRecoverySecret},
 * {@see \Erpify\Iam\Identity\Application\RedeemRecoverySecret} and
 * {@see \Erpify\Iam\Identity\Application\RevokeRecoverySecret} take `identity_user` before
 * `identity_recovery_secret` — the third because proving the current password reads the user row, which is
 * what made revocation a two-lock path; {@see \Erpify\Iam\Identity\Application\EnrolTotpFactor},
 * {@see \Erpify\Iam\Identity\Application\ConfirmTotpFactor},
 * {@see \Erpify\Iam\Identity\Application\GenerateRecoveryCodes},
 * {@see \Erpify\Iam\Identity\Application\DisableTotpFactor} (then the keystore row, as the erasure does),
 * {@see \Erpify\Iam\Identity\Application\ResetSecondFactor} (then the keystore row and the sessions) and
 * {@see \Erpify\Iam\Identity\Application\VerifySecondStep} take `identity_user` before `identity_totp_factor`.
 * The second step does so in a unit of its own that commits before the operation it guards opens its own, which
 * takes `identity_user` again: the two units run in sequence and never nest, so a re-proof holds at most one of them
 * at a time and adds no pair the chain could close a cycle with.
 * Two of them close a cycle with the chain's opposite order, and a
 * cycle in a wait-for graph is `40P01`.
 *
 * **The chain is the member that conforms, and the rule is not a probability estimate.** The order of a shared
 * pair is fixed by whichever path cannot move — and the two cycles pin their order for different reasons,
 * which is worth stating because one rule does not cover both. In the first, an accept arrives holding a token
 * and learns which identity it concerns only after reading the invitation it has already locked: no degrees of
 * freedom at all. In the second, all three participants know both ids up front, and what pins the reset paths
 * is their own correctness — the user row lock is the supersede mutex the forgot path needs before its
 * delete+insert, and the status re-read under it is what walls a completion an administrator has just
 * suspended. The recovery-secret pair is pinned the first way: a redemption arrives holding only the
 * presented credential and learns which identity to lock from the row its selector resolves, so it has no
 * freedom to take the user first by choice — it takes it first because that is the only id it has.
 * {@see FulfilIdentityErasure} is pinned by none of them, so it is the one that conforms.
 *
 * What is asserted is therefore a POSITION — the whole sequence — and not that each statement ran. A lock
 * taken second orders nothing that has not already happened, so a test counting calls would pass over the
 * single arrangement the operation exists to forbid. Nothing in the PRE-EXISTING suite goes red on a
 * reordering: the counts in the result, the compliance entries and every anonymiser assertion are all
 * order-blind. Its sibling below is the other half, not a redundancy.
 *
 * What a green proves is that the USE CASES reach for the tables in this order. The session, audit, event-store
 * and Documents positions asserted here come from doubles that write to the journal; the functional sibling asks
 * the real database about the identity and invitation rows and which Documents rows are held, and nothing else,
 * so the session, audit and event-store positions are not probed on a real connection. That the production adapters
 * really take a lock where the doubles record one is a different claim, and its instrument is
 * {@see \Erpify\Tests\Functional\Iam\Identity\ErasureLockOrderFunctionalTest}.
 *
 * **The image row has a place in this order too, and the chain does not reach it.** The identity erasure takes no
 * image row. What is pinned is the shared attach service: its attach unit locks only the owner's row and the image row
 * is written by the upload unit, so no unit takes both
 * (`ImageAttachmentTest::noUnitOfWorkTakesBothTheOwnerRowAndAnImageRow`).
 * A unit that ever takes both, an erasure that releases an avatar included, has to take the owner's row first.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(FulfilIdentityErasure::class)]
#[CoversClass(EraseIdentitySubject::class)]
final class ErasureLockOrderTest extends TestCase
{
    private const string ACTING_ADMIN_ID = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a90';

    private const string ORGANIZATION_ID = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a50';

    private const string SUBJECT = UserMother::DEFAULT_ID;

    #[Test]
    public function theChainAcquiresInTheOrderEveryOtherPathAlreadyAgreesOn(): void
    {
        $journal = new LockOrderJournal();
        $invitations = new InMemoryInvitationRepository($this->invitationFor(UserMother::DEFAULT_ID));
        $tokens = new InMemoryPasswordResetTokenRepository(PasswordResetTokenMother::pendingFor());
        $secrets = new InMemoryRecoverySecretRepository(RecoverySecretMother::mintedFor());
        $users = new InMemoryUserRepository(UserMother::create());

        $result = $this->useCase($users, $tokens, $secrets, $invitations, $journal)
            ->execute(UserMother::DEFAULT_ID)
        ;

        // Not decoration: a statement that matches no row takes no lock, so a chain measured over an empty
        // store would record its sequence and prove nothing about the locks that sequence is about.
        $this->assertTrue($result->identityErased);
        $this->assertSame(1, $result->invitationsDeleted);
        $this->assertSame(1, $result->resetTokensDeleted);
        $this->assertSame(1, $result->recoverySecretsDeleted);
        $this->assertSame(1, $result->totpFactorsDeleted);

        $this->assertSame(
            [
                LockOrderJournal::IAM_INVITATION,
                LockOrderJournal::IDENTITY_USER,
                LockOrderJournal::PASSWORD_RESET_TOKEN,
                LockOrderJournal::RECOVERY_SECRET,
                LockOrderJournal::TOTP_FACTOR,
            ],
            $journal->crossTableOrder(),
            'The erasure chain no longer acquires in the order the accept, revoke, reset, recovery-secret and '
            . 'second-factor paths agree on. Swapping any adjacent pair re-opens an ABBA deadlock with a path that '
            . 'cannot reorder itself, and the deadlock surfaces as a 503 with nothing in the code to explain it.',
        );
    }

    #[Test]
    public function theSubjectRowIsHeldBeforeTheTrailIsLocked(): void
    {
        // The late audit writers take the subject's `identity_user` row before they write a row naming it, so
        // what keeps such a row from committing after the trail pass is that this chain holds that row FIRST.
        // Lock the trail ahead of it and a writer can slip its row in between the pass and the identity lock.
        $journal = new LockOrderJournal();
        $users = new InMemoryUserRepository(UserMother::create());
        $trailLock = new RecordingAuditSubjectRowLock();
        $trailLock->lockOrderJournal = $journal;

        $this->useCase(
            $users,
            new InMemoryPasswordResetTokenRepository(PasswordResetTokenMother::pendingFor()),
            new InMemoryRecoverySecretRepository(RecoverySecretMother::mintedFor()),
            new InMemoryInvitationRepository($this->invitationFor(UserMother::DEFAULT_ID)),
            $journal,
            trailLock: $trailLock,
        )->execute(UserMother::DEFAULT_ID);

        $order = $journal->crossTableOrder();
        $identity = \array_search(LockOrderJournal::IDENTITY_USER, $order, true);
        $trail = \array_search(LockOrderJournal::AUDIT_LOG, $order, true);
        $this->assertIsInt($identity, 'the chain holds the subject row');
        $this->assertIsInt($trail, 'the chain locks the trail');
        $this->assertLessThan(
            $trail,
            $identity,
            'The subject row must be held before the trail is locked, or a late audit writer can commit a row '
            . 'naming the subject after the pass that should have redacted it.',
        );
    }

    #[Test]
    public function theSubjectsSessionsAreHeldBeforeTheBusinessLogIsAnonymised(): void
    {
        // A revocation locks the session row and appends a `SessionRevoked` naming the user in the same
        // transaction. The purge waits on that lock, so only a pass that runs AFTER the purge is guaranteed to
        // see the committed event; run before it, the event lands after the pass and names the person for ever.
        $journal = new LockOrderJournal();
        $sessions = new InMemorySessionRepository();
        $sessions->lockOrderJournal = $journal;

        $eventStore = new RecordingEventStoreSubjectAnonymiser();
        $eventStore->lockOrderJournal = $journal;

        $this->useCase(
            new InMemoryUserRepository(UserMother::create()),
            new InMemoryPasswordResetTokenRepository(PasswordResetTokenMother::pendingFor()),
            new InMemoryRecoverySecretRepository(RecoverySecretMother::mintedFor()),
            new InMemoryInvitationRepository($this->invitationFor(UserMother::DEFAULT_ID)),
            $journal,
            sessions: $sessions,
            eventStore: $eventStore,
        )->execute(UserMother::DEFAULT_ID);

        $order = $journal->crossTableOrder();
        $identity = \array_search(LockOrderJournal::IDENTITY_USER, $order, true);
        $session = \array_search(LockOrderJournal::IAM_SESSION, $order, true);
        $businessLog = \array_search(LockOrderJournal::EVENT_STORE, $order, true);
        $this->assertIsInt($identity, 'the chain holds the subject row');
        $this->assertIsInt($session, "the chain locks the subject's sessions");
        $this->assertIsInt($businessLog, 'the chain anonymises the business log');
        $this->assertLessThan(
            $session,
            $identity,
            'The subject row must be held before the sessions, the order recovery-secret redemption already takes.',
        );
        $this->assertLessThan(
            $businessLog,
            $session,
            'The sessions must be purged before the business log is anonymised, or a revocation already holding a '
            . 'session row commits a SessionRevoked naming the subject after the pass that should have reached it.',
        );
    }

    #[Test]
    public function theDocumentsPurgeFollowsTheIdentitySessionAuditAndEventStoreLocks(): void
    {
        // Documents sits last in the global lock order: a flow that holds one of its rows never reaches for an
        // identity, session, audit or business-log row afterwards, so an erasure that took them in that order
        // and reached Documents last cannot close a cycle with it. Moved ahead of any of them, the erasure
        // would hold a document row while waiting on rows another transaction takes in the opposite order.
        //
        // Within Documents: upload intents, then documents, then custody rows (ADR documents-custody-log D6).
        $journal = new LockOrderJournal();
        $sessions = new InMemorySessionRepository();
        $sessions->lockOrderJournal = $journal;

        $eventStore = new RecordingEventStoreSubjectAnonymiser();
        $eventStore->lockOrderJournal = $journal;

        $trailLock = new RecordingAuditSubjectRowLock();
        $trailLock->lockOrderJournal = $journal;

        $documents = new RecordingPersonReferenceErasure();
        $documents->lockOrderJournal = $journal;

        $this->useCase(
            new InMemoryUserRepository(UserMother::create()),
            new InMemoryPasswordResetTokenRepository(PasswordResetTokenMother::pendingFor()),
            new InMemoryRecoverySecretRepository(RecoverySecretMother::mintedFor()),
            new InMemoryInvitationRepository($this->invitationFor(UserMother::DEFAULT_ID)),
            $journal,
            trailLock: $trailLock,
            sessions: $sessions,
            eventStore: $eventStore,
            documents: $documents,
        )->execute(UserMother::DEFAULT_ID);

        $order = $journal->crossTableOrder();
        $positions = [];

        $cases = [
            LockOrderJournal::IDENTITY_USER,
            LockOrderJournal::AUDIT_LOG,
            LockOrderJournal::IAM_SESSION,
            LockOrderJournal::EVENT_STORE,
            LockOrderJournal::UPLOAD_INTENT,
            LockOrderJournal::DOCUMENT,
            LockOrderJournal::DOCUMENT_CUSTODY,
        ];

        foreach ($cases as $table) {
            $position = \array_search($table, $order, true);
            $this->assertIsInt($position, \sprintf('the chain reaches %s', $table));
            $positions[$table] = $position;
        }

        $this->assertSame([self::SUBJECT], $documents->erasedSubjects);
        $this->assertSame(
            [
                LockOrderJournal::IDENTITY_USER,
                LockOrderJournal::AUDIT_LOG,
                LockOrderJournal::IAM_SESSION,
                LockOrderJournal::EVENT_STORE,
                LockOrderJournal::UPLOAD_INTENT,
                LockOrderJournal::DOCUMENT,
                LockOrderJournal::DOCUMENT_CUSTODY,
            ],
            \array_values(\array_intersect($order, \array_keys($positions))),
            'The Documents purge must come after the identity, audit, session and event-store locks, and take '
            . 'the upload intents, then the documents, then their custody rows.',
        );
    }

    #[Test]
    public function anAdministratorIsRefusedBeforeAnyOfTheFourTablesIsReachedFor(): void
    {
        // The UNLOCKED guard is a precondition and belongs ahead of every acquisition — including the
        // invitation purge, whose position is immediately after it. Moving the purge one statement earlier
        // would take write locks on `iam_invitation` for a transaction about to abort, blocking exactly the
        // accept-versus-revoke pair this ordering exists to protect. The rollback hides the damage; the
        // contention is the cost, and this is what measures it. The guard that DECIDES runs after the purge
        // and cannot run before it — it locks the subject's row, which the chain may not take first — so what
        // this case pins is that the ordinary refusal, the one that fires when the subject was already an
        // administrator, still costs no write lock at all.
        $journal = new LockOrderJournal();
        $invitations = new InMemoryInvitationRepository($this->invitationFor(UserMother::DEFAULT_ID));
        $tokens = new InMemoryPasswordResetTokenRepository(PasswordResetTokenMother::pendingFor());
        $secrets = new InMemoryRecoverySecretRepository(RecoverySecretMother::mintedFor());
        $users = new InMemoryUserRepository(UserMother::create());

        // Caught rather than declared with expectException + finally: on the mutation this exists to catch the
        // finally would throw its own ExpectationFailedException, PHP would discard the refusal it replaced,
        // and PHPUnit would report "not an instance of AdministratorErasureRequiresDemotion" — red for the
        // right reason but naming the wrong one.
        try {
            $this->useCase($users, $tokens, $secrets, $invitations, $journal, administrators: [
                UserMother::DEFAULT_ID => true,
                self::ACTING_ADMIN_ID => true,
            ])->execute(UserMother::DEFAULT_ID);
            $this->fail('Expected AdministratorErasureRequiresDemotion.');
        } catch (AdministratorErasureRequiresDemotion) {
            // refused inside the transaction, before any of the three tables is reached for
        }

        $this->assertSame([], $journal->tablesLockedInOrder);
    }

    /**
     * Every collaborator that reaches one of the three tables writes to ONE journal, the administrator
     * directory included — its set lock is over `identity_user` rows, so leaving it out would let a caller
     * insert an acquisition on that table ahead of the others and keep the sequence looking untouched.
     *
     * @param array<string, bool> $administrators admin user id => backing user exists AND is ACTIVE. The
     *                                            subject's own absence from it is what lets the erasure past
     *                                            the demotion refusal
     */
    private function useCase(
        InMemoryUserRepository $users,
        InMemoryPasswordResetTokenRepository $tokens,
        InMemoryRecoverySecretRepository $secrets,
        InMemoryInvitationRepository $invitations,
        LockOrderJournal $journal,
        array $administrators = [self::ACTING_ADMIN_ID => true],
        ?RecordingAuditSubjectRowLock $trailLock = null,
        ?InMemorySessionRepository $sessions = null,
        ?RecordingEventStoreSubjectAnonymiser $eventStore = null,
        ?RecordingPersonReferenceErasure $documents = null,
    ): FulfilIdentityErasure {
        $users->lockOrderJournal = $journal;
        $tokens->lockOrderJournal = $journal;
        $secrets->lockOrderJournal = $journal;
        $invitations->lockOrderJournal = $journal;
        $factors = new InMemoryTotpFactorRepository(TotpFactorMother::pendingFor());
        $factors->lockOrderJournal = $journal;

        $administratorDirectory = new InMemoryActiveAdministratorDirectory($administrators);
        $administratorDirectory->lockOrderJournal = $journal;

        return new FulfilIdentityErasure(
            new EraseIdentitySubject(
                $users,
                $tokens,
                $secrets,
                $factors,
                new InMemoryKeystore(),
                new InlineTransactionManager(),
                IdentityImageAttachments::detached(),
                new InMemoryOwedAdministratorAlertRepository(),
            ),
            new OrderedAuditSubjectTrailErasure(
                $trailLock ?? new RecordingAuditSubjectRowLock(),
                new RecordingAuditActorAnonymiser(matchCount: 0),
                new RecordingAuditResourceAnonymiser(matchCount: 0),
            ),
            $eventStore ?? new RecordingEventStoreSubjectAnonymiser(),
            $administratorDirectory,
            new PurgeUserSessions($sessions ?? new InMemorySessionRepository()),
            new PurgeUserMembership(new InMemoryMembershipRepository()),
            new PurgeUserInvitations($invitations),
            new RecordingAuditLogger(),
            new FixedActorContextFactory(ActorContext::forUser(self::ACTING_ADMIN_ID)),
            new InlineTransactionManager(),
            new InMemoryErasureResweepRepository(),
            $documents ?? new RecordingPersonReferenceErasure(),
            AccountActs::onAPersonOfNoOtherOrganization(),
            new NoTenantContext(),
        );
    }

    private function invitationFor(string $userId): Invitation
    {
        $generated = SingleUseToken::mint(new DateTimeImmutable('2026-08-07T13:00:00+00:00'));
        $invitation = Invitation::create(Uuid::generate(), self::ORGANIZATION_ID, $userId, $generated->token);
        $invitation->pullDomainEvents();

        return $invitation;
    }
}
