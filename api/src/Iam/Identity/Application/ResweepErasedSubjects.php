<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use DateTimeImmutable;
use Erpify\Iam\Identity\Domain\Entity\ErasureResweep;
use Erpify\Iam\Identity\Domain\Repository\ErasureResweepRepository;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Iam\Invitation\Application\PurgeUserInvitations;
use Erpify\Iam\Session\Application\PurgeUserSessions;
use Erpify\Shared\Audit\Application\AuditLogger;
use Erpify\Shared\Audit\Application\AuditSubjectTrailErasure;
use Erpify\Shared\Audit\Domain\AuditErasureEvidence;
use Erpify\Shared\Audit\Domain\AuditLevel;
use Erpify\Shared\Audit\Domain\AuditResource;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Event\Application\EventStoreSubjectAnonymiser;
use Erpify\Shared\Event\Application\SubjectPseudonym;
use Erpify\Shared\Event\Application\SubjectPseudonymisation;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Privacy\Application\PersonReferenceErasure;
use Throwable;

/**
 * Re-runs the erasure's anonymising passes over every subject erased within the last window, then forgets the
 * subjects whose window has closed.
 *
 * {@see FulfilIdentityErasure} rewrites every row naming the subject that exists when it runs. A request
 * already in flight when it starts can still commit one afterwards — an access-log or request-boundary audit
 * row, a session row, a session event, another organization's invitation to them — and those writers are an open
 * set rather than a list. This covers the class instead: whatever names the subject on either audit axis, in
 * `event_store`, in `iam_session` or in `iam_invitation` while its row is scheduled is rewritten on the next tick
 * that runs, whoever wrote it. A subject is scheduled for one window
 * ({@see ErasureResweep::WINDOW}) from the instant the erasure built its row, and forgotten by the first successful
 * tick after that. `docs/adr/audit-activity-log.md` D4.2 is the decision and records what it leaves uncovered.
 *
 * **The passes are the erasure's own, unchanged.** Each matches by value and a second run over clean tables
 * rewrites nothing, so re-running them adds no mutation to the closed set either log admits. The event-store
 * pass matches by value across every kind of aggregate, which is why the erasure runs it only for a subject
 * whose identity was live; a row here is written only for such a subject, and a tick that finds an identity
 * under the subject's id again — a fixture or seed recreating it — forgets the row instead of sweeping a live
 * person's sessions and trail.
 *
 * **Every tick mints a fresh pseudonym**, never the erasure's: carrying that one forward would need it stored
 * beside the real id, the mapping table D4 vetoes. Within one tick both audit axes and the business log share
 * it, for the same reason the erasure shares one.
 *
 * A tick that rewrote something writes `GDPR_ERASURE_EXECUTED` carrying the new pseudonym, because D4.1
 * treats an erased row whose pseudonym appears in no compliance entry as a violation. A tick that rewrote
 * nothing writes nothing, so an idle window costs no audit rows.
 *
 * **One transaction per subject, and one subject's failure never holds back another.** Subjects are swept
 * oldest first, so a failure that ended the tick would starve every newer subject for as long as it repeated,
 * keeping their real ids past the window too. Each failure is therefore caught where it happens and the tick
 * goes on; {@see \Erpify\Shared\Persistence\Infrastructure\DoctrineTransactionManager} reopens an
 * EntityManager a failed commit closed, and the row is forgotten by subject id rather than through the entity
 * read before it, so nothing after the failure depends on the manager that failed. The failures are raised
 * together once the others are done ({@see ErasureResweepIncomplete}), which is what keeps the tick visible at
 * `critical`; a failing subject keeps its row, is retried on the next tick, and is reported by the detective
 * source once it outlives its window. The lock order is the erasure's — invitations, then audit rows, then
 * sessions, then the business log, then the Documents rows, for the reason {@see FulfilIdentityErasure} purges
 * sessions first — with `identity_user` absent because the row is gone.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class ResweepErasedSubjects
{
    private const string ERASURE_ACTION = AuditErasureEvidence::ACTOR_TRAIL_ERASED;

    public function __construct(
        private ErasureResweepRepository $erasureResweeps,
        private UserRepository $users,
        private AuditSubjectTrailErasure $auditTrail,
        private EventStoreSubjectAnonymiser $eventStoreSubjectAnonymiser,
        private PurgeUserSessions $purgeUserSessions,
        private AuditLogger $auditLogger,
        private TransactionManager $transactionManager,
        private Clock $clock,
        private PersonReferenceErasure $personReferenceErasure,
        private PurgeUserInvitations $purgeUserInvitations,
    ) {
    }

    /**
     * @throws ErasureResweepIncomplete when one or more subjects could not be swept, after every other was
     *
     * @return int rows rewritten or deleted across every subject swept, in this tick
     */
    public function resweep(): int
    {
        $now = $this->clock->now();
        $scheduled = $this->erasureResweeps->findAll();
        $rewritten = 0;
        $failures = [];

        foreach ($scheduled as $erasureResweep) {
            $subjectId = $erasureResweep->subjectId();
            $scheduledAt = $erasureResweep->getCreatedAt();
            $windowClosed = $erasureResweep->windowClosedAt($now);

            try {
                $rewritten += $this->transactionManager->transactional(
                    fn (): int => $this->resweepSubject($subjectId, $scheduledAt, $windowClosed),
                );
            } catch (Throwable $throwable) {
                $failures[] = $throwable::class;
            }
        }

        if ([] !== $failures) {
            throw ErasureResweepIncomplete::after($failures, \count($scheduled));
        }

        return $rewritten;
    }

    /**
     * The last tick of a subject's window sweeps before it forgets, in the same transaction, so a closed
     * window never loses the sweep it was owed to a failure between the two. The row is forgotten only as it
     * was read: an erasure that restarted the window meanwhile is owed the hour it restarted.
     */
    private function resweepSubject(string $subjectId, DateTimeImmutable $scheduledAt, bool $windowClosed): int
    {
        if ($this->users->findById($subjectId) instanceof \Erpify\Iam\Identity\Domain\Entity\User) {
            $this->erasureResweeps->deleteForSubject($subjectId, $scheduledAt);

            return 0;
        }

        $invitationsDeleted = $this->purgeUserInvitations->purge($subjectId);
        $subject = AuditResource::of(FulfilIdentityErasure::SUBJECT_RESOURCE_TYPE, $subjectId);

        $anonymisation = $this->auditTrail->beginForSubject($subject);
        $resourceRows = $this->auditTrail->completeForSubject($subject, $anonymisation)
            + $this->auditTrail->completeForSubject(
                AuditResource::of(FulfilIdentityErasure::AVATAR_RESOURCE_TYPE, $subjectId),
                $anonymisation,
            );
        $sessionsDeleted = $this->purgeUserSessions->purge($subjectId);
        $eventRows = $this->eventStoreSubjectAnonymiser->anonymise(SubjectPseudonymisation::of(
            subjectId: $subjectId,
            pseudonym: SubjectPseudonym::fromString($anonymisation->pseudonym),
        ));

        // After every table the erasure's lock order puts ahead of the seam, as in the erasure itself. A request
        // in flight when the erasure ran can commit a row naming the subject after it — a document, a custody
        // row, a preferences row — and this is where that row is rewritten or removed.
        $contextReferences = $this->personReferenceErasure->eraseReferencesTo($subjectId)->total();

        $rewritten = $anonymisation->affectedRows + $resourceRows + $eventRows + $sessionsDeleted + $invitationsDeleted
            + $contextReferences;

        if ($rewritten > 0) {
            $this->auditLogger->log(self::ERASURE_ACTION, AuditLevel::SECURITY, null, [
                'affected_rows' => $anonymisation->affectedRows,
                'anonymized_actor_id' => $anonymisation->pseudonym,
                'anonymized_resource_rows' => $resourceRows,
                'anonymized_event_rows' => $eventRows,
                'sessions_deleted' => $sessionsDeleted,
                'invitations_deleted' => $invitationsDeleted,
                'context_references_erased' => $contextReferences,
                'resweep' => true,
            ]);
        }

        if ($windowClosed) {
            $this->erasureResweeps->deleteForSubject($subjectId, $scheduledAt);
        }

        return $rewritten;
    }
}
