<?php

declare(strict_types=1);

namespace Erpify\Shared\Audit\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Erpify\Shared\Audit\Application\AuditSubjectRowLock;
use Erpify\Shared\Audit\Domain\AuditResource;
use Erpify\Shared\Audit\Domain\Exception\AuditSubjectLockRequiresTransaction;
use Erpify\Shared\Tenancy\Infrastructure\Dbal\RowSecurityOrganization;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * {@link AuditSubjectRowLock} over `audit_log` via plain DBAL: one `SELECT … ORDER BY id FOR UPDATE` across
 * the union of the two axes, which is the whole mechanism — the rows come back in primary-key order, so two
 * concurrent erasures acquire their shared rows in the same sequence and one blocks instead of deadlocking.
 *
 * **The `ORDER BY` is load-bearing, not tidiness.** Postgres promises no stable scan order across plans, and
 * the two axes are served by different indexes (`audit_log_actor_idx` and `audit_log_resource_idx`), so the
 * union is a bitmap-or whose output order is a planner decision. Without the clause two callers can walk the
 * same rows in opposite directions and reproduce exactly the cycle this class exists to prevent.
 *
 * **The result is walked, not merely executed.** Row locks are taken as rows are produced, so leaving them
 * unread would make the guarantee depend on the driver's buffering. The set is iterated rather than
 * collected: the ids are never wanted — the anonymisers re-derive their own row sets from their own
 * predicates, since this class fixes the ORDER and never the membership — and collecting them would build a
 * PHP array proportional to the subject's whole history inside the transaction that is holding the locks.
 * What this bounds is the PHP heap; the driver still receives the full result set, which is the price of
 * locking N rows in a fixed order.
 *
 * **A transaction is required, and its absence is loud.** Postgres releases a `FOR UPDATE` at the end of the
 * statement that took it, so a caller with none open would get the rows, get no error, and hold nothing by
 * the time the anonymisers run — the defect back in place with every gate green.
 *
 * Unless one organization is named, the rows are the subject's in every organization and in none
 * ({@see RowSecurityOrganization::reachingRowsNaming()}). Either way they are the set the anonymisers go on to rewrite:
 * one locked short of it would leave the rest to be taken in whatever order their own statements reach them.
 *
 * **Why no `AND` narrowing by `resource_erased`/`actor_erased`.** Excluding already-anonymised rows would
 * make the two callers' lock sets diverge, which is the same defect in a new place: the set has to be a
 * function of the subject and the reach alone. Idempotency stays where it already is, in the anonymisers' own
 * predicates.
 *
 * What it does NOT cover: rows another transaction commits between this lock and the anonymisers' UPDATEs.
 * Under `READ COMMITTED` those are visible to the UPDATE and were never locked here, and they CAN still form a
 * cycle — two erasures whose locked sets did not overlap can each acquire one of a newly committed reciprocal
 * pair from their own statements, in opposite orders. "A committed row is held by nobody" is true at commit
 * time and beside the point, because each erasure then acquires it. What keeps that unreachable is not this
 * class: it is the administrator refusal, since a reciprocal pair requires both subjects to have acted on each
 * other as administrators, and `AdministratorErasureRequiresDemotion` refuses to erase an identity that still
 * carries the role. Read this as the boundary of the guarantee — a lock over the erasure's own pair of
 * statements, never a claim about the table.
 *
 * Nor does it hold back a row that names the subject and commits AFTER the anonymisers ran — such a row was not
 * there to lock. Keeping a late writer from producing one is the job of the context that owns the subject, which
 * serialises its own writers on the subject's row ahead of this lock, in the erasure's order; a row that escapes
 * that anyway is what `identity:gdpr:reconcile-subject-references` reports.
 */
#[AsAlias(AuditSubjectRowLock::class)]
final readonly class DbalAuditSubjectRowLock implements AuditSubjectRowLock
{
    public function __construct(
        private Connection $connection,
        private RowSecurityOrganization $rowSecurity,
    ) {
    }

    #[Override]
    public function lock(AuditResource $subject, ?string $organizationId = null): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw AuditSubjectLockRequiresTransaction::forSubject($subject->type);
        }

        $lock = fn (): int => \iterator_count($this->connection->iterateColumn(
            'SELECT id FROM audit_log WHERE (actor_id = CAST(:subject_id AS UUID) '
            . 'OR (resource_type = :resource_type AND resource_id = CAST(:subject_id AS UUID)))'
            . (null === $organizationId ? '' : ' AND organization_id = CAST(:organization_id AS UUID)')
            . ' ORDER BY id FOR UPDATE',
            [
                'subject_id' => $subject->id,
                'resource_type' => $subject->type,
                ...(null === $organizationId ? [] : ['organization_id' => $organizationId]),
            ],
        ));

        $this->rowSecurity->reachingRowsNaming([$subject->id], $lock);
    }
}
