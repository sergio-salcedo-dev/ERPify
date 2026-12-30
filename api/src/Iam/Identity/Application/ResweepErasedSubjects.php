<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\Entity\ErasureResweep;
use Erpify\Iam\Identity\Domain\Repository\ErasureResweepRepository;
use Erpify\Shared\Audit\Application\AuditLogger;
use Erpify\Shared\Audit\Domain\AuditErasureEvidence;
use Erpify\Shared\Audit\Domain\AuditLevel;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Persistence\Application\TimeBound;
use Erpify\Shared\Persistence\Application\TimeBoundTransaction;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Tenancy\Application\OrganizationScope;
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
 * whose identity was live; a row here is written only for such a subject, and a tick that finds the subject
 * back ({@see ReturnedSubjects}) forgets the row instead of sweeping a live person's sessions and trail.
 *
 * **Somebody who left one organization and keeps their account is swept too, in that organization's rows alone**
 * ({@see LeaveOrganization}): a request of theirs, or about them, can be in flight there just the same.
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
 * EntityManager a failed commit closed, and the row is forgotten by a statement rather than through the entity
 * read before it, so nothing after the failure depends on the manager that failed. The failures are raised
 * together once the others are done ({@see ErasureResweepIncomplete}), which is what keeps the tick visible at
 * `critical`; a failing subject keeps its row, is retried on the next tick, and is reported once it outlives its
 * window ({@see ReconcileErasedSubjectReferences}, or {@see ReconcilePeopleOfOrganizations} for one
 * organization's). The lock order is the erasure's — invitations, then audit rows, then
 * sessions, then the business log, then the Documents rows, for the reason {@see FulfilIdentityErasure} purges
 * sessions first — with `identity_user` absent because the row is gone.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class ResweepErasedSubjects
{
    private const string ERASURE_ACTION = AuditErasureEvidence::ACTOR_TRAIL_ERASED;

    /** Longer than whoever holds the person for a moment; past it the tick leaves them for the next one. */
    private const int LOCK_MILLISECONDS = 5_000;

    public function __construct(
        private ErasureResweepRepository $erasureResweeps,
        private ReturnedSubjects $returned,
        private EraseSubjectReferences $references,
        private OrganizationScope $organizations,
        private AuditLogger $auditLogger,
        private TransactionManager $transactionManager,
        private TimeBoundTransaction $timeBoundTransaction,
        private Clock $clock,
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
            try {
                $rewritten += $this->sweep($erasureResweep, $erasureResweep->windowClosedAt($now));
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
     * What an organization scheduled is swept acting for it, so the entry the sweep writes is that organization's.
     */
    private function sweep(ErasureResweep $scheduled, bool $windowClosed): int
    {
        $organizationId = $scheduled->organizationId();

        if (null !== $organizationId) {
            return $this->organizations->within(
                $organizationId,
                fn (): int => $this->sweepWhoLeft($scheduled, $windowClosed),
            );
        }

        return $this->transactionManager->transactional(
            fn (): int => $this->resweepSubject($scheduled, $windowClosed),
        );
    }

    /**
     * Whoever left one organization goes on signing in to another, and their row is what that waits for. Nearly every
     * tick finds nothing of theirs, so the first run holds nobody and stands only when it rewrote nothing. One that
     * found something is undone and run again holding them, since they may have been admitted back meanwhile.
     * Neither waits long for a lock, so a row somebody holds costs the tick a while and not the persons after this one.
     */
    private function sweepWhoLeft(ErasureResweep $scheduled, bool $windowClosed): int
    {
        $bound = new TimeBound(self::LOCK_MILLISECONDS);

        try {
            return $this->timeBoundTransaction->run($bound, function () use ($scheduled, $windowClosed): int {
                $found = $this->resweepSubject($scheduled, $windowClosed);

                return 0 === $found ? 0 : throw new RowsLeftToRewrite();
            });
        } catch (RowsLeftToRewrite) {
            return $this->timeBoundTransaction->run(
                $bound,
                function () use ($scheduled, $windowClosed): int {
                    $this->returned->hold($scheduled);

                    return $this->resweepSubject($scheduled, $windowClosed);
                },
            );
        }
    }

    /**
     * The last tick of a subject's window sweeps before it forgets, in the same transaction, so a closed
     * window never loses the sweep it was owed to a failure between the two. The row is forgotten only as it
     * was read: an erasure that restarted the window meanwhile is owed the hour it restarted.
     */
    private function resweepSubject(ErasureResweep $scheduled, bool $windowClosed): int
    {
        if ($this->returned->include($scheduled)) {
            $this->erasureResweeps->delete($scheduled);

            return 0;
        }

        $erased = $this->references->erase($scheduled->subjectId(), $scheduled->organizationId());

        if ($erased->total() > 0) {
            $this->auditLogger->log(
                self::ERASURE_ACTION,
                AuditLevel::SECURITY,
                null,
                [...$erased->evidence(), 'resweep' => true],
            );
        }

        if ($windowClosed) {
            $this->erasureResweeps->delete($scheduled);
        }

        return $erased->total();
    }
}
