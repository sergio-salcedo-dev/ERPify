<?php

declare(strict_types=1);

namespace Erpify\Shared\Audit\Infrastructure\Persistence;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Erpify\Shared\Audit\Application\AuditLogPruner;
use Erpify\Shared\Audit\Domain\ActorType;
use Erpify\Shared\Audit\Domain\AuditErasureEvidence;
use Erpify\Shared\Audit\Domain\AuditRedaction;
use Erpify\Shared\Audit\Domain\AuditRetentionThreshold;
use Erpify\Shared\Persistence\Infrastructure\PostgresAdvisoryLock;
use InvalidArgumentException;
use Override;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * {@link AuditLogPruner} backed by the `audit_log` table — the sole `DELETE` against the otherwise
 * append-only log (see {@see DbalAuditLogWriter}, which deliberately carries no delete path), and the
 * `UPDATE` that bounds what the rows exempt from it keep.
 *
 * **Two statements per level, in this order: the `DELETE`, then the metadata clear.** The rows of
 * {@see AuditErasureEvidence::ACTIONS} are never deleted, so the window that minimises every other row would
 * otherwise never reach the acting administrator's `ip` and `user_agent` sealed on them. Once such a row is
 * past the same threshold the `DELETE` applies at its level, both columns are set to `NULL`; the row and its
 * `actor_id` stay, because the attribution is what the evidence is for. `NULL`, never
 * {@see AuditRedaction::SENTINEL}: the sentinel means "an erasure axis anonymised this", and retention is not
 * one. It never rewrites a row another policy already resolved, and two policies write the sentinel:
 * `actor_erased = FALSE` keeps it off a row the actor pass redacted, and `NOT (actor_type = 'anonymous' AND
 * resource_erased)` off one the resource pass redacted — the only rows that pass writes the sentinel on. Not
 * `resource_erased = FALSE` alone: a `GDPR_SUBJECT_ERASED` row names its subject as its resource, so that pass
 * raises the flag on it while leaving the administrator's real address in place, and this statement has to
 * reach it. An empty-string `user_agent` counts as present and is nulled too; it holds nothing personal.
 * It writes neither `level`, `occurred_on` nor `action`, so it cannot shorten a batch of the `DELETE`, and it
 * takes its rows ascending by `id`, the order `DbalAuditActorAnonymiser` imposes on itself and
 * `DbalAuditSubjectRowLock` imposes on the resource pass on the paths that take it. It carries no `LIMIT`:
 * after the `DELETE` of its level the only rows past the threshold are exempt ones, so it writes the evidence
 * rows that crossed the threshold since the last run and reads every evidence row of that level past it —
 * through `audit_log_level_idx`, as `AuditPrunePlanFunctionalTest` measures.
 *
 * Two production-shaping concerns, both for a write-heavy table rather than a measured hotspot (the app is
 * pre-production):
 * - **Chunked**: each level is drained in `id`-keyed batches (`DELETE … WHERE id IN (SELECT … LIMIT n)`), so
 *   no single statement holds a long lock or generates a large dead-tuple burst. What a batch costs turns on
 *   one premise — whether `id` order tracks `occurred_on` order — and `audit_log_level_idx
 *   (level, occurred_on)` served no regime measured. UUID v7 orders by **mint** time, so the two coincide
 *   only while rows are written as they occur. Measured on PostgreSQL 18 over 2M rows seeded that way: a
 *   large sweep (~1.2M eligible) is an `audit_log_pkey` scan at ~4 ms a batch, because the oldest ids ARE
 *   the eligible rows; the drain tail (~8k eligible) sorted a scan of an index led by `occurred_on` instead, ~7 ms
 *   against ~2 ms unordered, which is where the ordering is paid for in the steady state.
 * - **A backfill breaks that premise, and it — not the steady state — is the exposure.** Historical rows
 *   imported behind a prefix of recent ineligible ones hold the largest ids and the smallest `occurred_on`,
 *   so the ascending scan crosses the whole ineligible prefix on every batch. Measured with 1.5M eligible
 *   behind 500k ineligible: ~134 ms a batch, discarding 500k rows each time, against ~4 ms correlated.
 *   Ordering on `(occurred_on, id)` would fix it and an index on them would serve it — and it is
 *   refused, because the prune would stop acquiring in the `id` order the erasure paths use and the deadlock
 *   comes back. The backfill cost is the price of the lock order, paid deliberately. A `(level, id)` index
 *   was built and measured in both regimes and declined in both: the planner chose it in neither.
 * - **Serialised**: the whole sweep runs under one session-level advisory lock, so a second prune (e.g. an
 *   accidentally-scaled scheduler) is skipped rather than racing — defence in depth, not a correctness
 *   need (the delete is idempotent and prod runs a single-replica scheduler).
 *
 * It runs on the sweep connection, whose role no row-level security policy holds, because retention is the
 * installation's: on the application's connection it would find no row, delete nothing and report a clean run.
 *
 * Owns no transaction and does not swallow database failures. Each run logs its outcome — rows pruned and
 * exempt rows cleared, or skipped because another worker already holds the lock — so a perpetually-held lock
 * is visible rather than silently stopping retention.
 */
#[AsAlias(AuditLogPruner::class)]
final readonly class DbalAuditLogPruner implements AuditLogPruner
{
    private const string LOCK_NAME = 'audit_log_retention_prune';

    private const int DEFAULT_BATCH_SIZE = 5000;

    private PostgresAdvisoryLock $advisoryLock;

    public function __construct(
        #[Autowire(service: 'doctrine.dbal.sweep_connection')]
        private Connection $sweepConnection,
        #[Autowire(service: 'monolog.logger.observability')]
        private LoggerInterface $logger,
        private int $batchSize = self::DEFAULT_BATCH_SIZE,
    ) {
        if ($batchSize < 1) {
            throw new InvalidArgumentException(
                \sprintf('Audit prune batch size must be at least 1, got %d.', $batchSize),
            );
        }

        // On the connection that deletes: a session lock held by another would outlive, or be lost before, the work.
        $this->advisoryLock = new PostgresAdvisoryLock($sweepConnection);
    }

    #[Override]
    public function prune(AuditRetentionThreshold ...$plan): int
    {
        $removed = 0;
        $cleared = 0;

        $ran = $this->advisoryLock->withTryLock(
            self::LOCK_NAME,
            function () use ($plan, &$removed, &$cleared): void {
                foreach ($plan as $threshold) {
                    $removed += $this->drainLevel($threshold);
                    $cleared += $this->clearExemptRequestMetadata($threshold);
                }
            },
        );

        if (!$ran) {
            $this->logger->info('Audit retention prune skipped: another worker holds the lock.');

            return $removed;
        }

        $this->logger->info(
            'Pruned {removed} audit_log row(s) past retention; cleared the request metadata of {cleared} '
            . 'exempt row(s).',
            ['removed' => $removed, 'cleared' => $cleared],
        );

        return $removed;
    }

    private function drainLevel(AuditRetentionThreshold $threshold): int
    {
        $removed = 0;

        // Bound unconditionally, and `AuditRetentionThreshold` is what makes that safe: it refuses an empty
        // exemption at construction, so the one input that would render this placeholder as the literal
        // `NULL` — unknown for every row, and a prune that deletes nothing while reporting success — cannot
        // reach here. Composing the clause instead would restate that guarantee in this adapter, on a branch
        // no caller can enter and therefore no test can pin.
        $parameters = [
            'level' => $threshold->level->value,
            'threshold' => $threshold->deleteBefore,
            'batch' => $this->batchSize,
            'exemptActions' => $threshold->exemptActions,
        ];
        $types = [
            'threshold' => Types::DATETIMETZ_IMMUTABLE,
            'batch' => Types::INTEGER,
            'exemptActions' => ArrayParameterType::STRING,
        ];

        do {
            // The exemption belongs to the INNER select and must stay there. On the outer `DELETE` the inner
            // would still take `batchSize` ids, fewer rows would delete, `$deleted !== $this->batchSize` would
            // end the loop early, and eligible rows would be left unpruned — silently, with no error.
            // `ORDER BY id` is what makes that reachable by a test at all: without it the batch is whatever
            // the planner returns, so the mutation is only probabilistically observable.
            //
            // `FOR UPDATE` is what makes the ordering say anything about LOCKS, and ordering alone says
            // nothing: `LIMIT` blocks sublink pull-up, so the outer statement unique-ifies the subquery
            // through a blocking node — a `HashAggregate` in every plan observed — which discards its order,
            // and an unlocked ordered scan hands its ids to a probe running in hash order. Locking inside
            // the subquery puts `LockRows` directly above the ordered scan and below that node, so the whole
            // lock set is acquired ascending by `id` before the outer statement probes anything. That is the
            // order `DbalAuditActorAnonymiser` imposes on itself and `DbalAuditSubjectRowLock` imposes on
            // the resource pass, which orders nothing of its own — so the prune stops being the member of
            // the closed set of three mutations that can deadlock against the other two. Which node does the
            // unique-ification is a costed choice, not a contract; the conclusion holds for any of them,
            // because all of them block on the subplan before the outer statement takes a lock. Measured at
            // batch 5000: ~9.9 ms against ~9.3 ms, and ~17% more buffer touches, plus one `XLOG_HEAP_LOCK`
            // per row on top of the delete record.
            //
            // Its own cost, named because it is the same failure mode as the paragraph above: `FOR UPDATE`
            // under `LIMIT` re-checks a row after waiting on a concurrent writer, and a row that stops
            // matching — or that the waited-on transaction deleted — drops out without a replacement. That
            // is a short batch, and the drain ends early. It needs a concurrent writer touching `level`,
            // `occurred_on` or `action`, or a concurrent deleter. Neither anonymiser writes any of the three
            // and `DbalAuditLogWriter` only inserts, so within `src` the sole deleter is this class, which
            // `PostgresAdvisoryLock` serialises against another session running it. That lock excludes
            // nothing else: a migration, a test or an operator deleting rows by hand concurrently would end
            // a sweep early and silently.
            $deleted = (int) $this->sweepConnection->executeStatement(
                'DELETE FROM audit_log WHERE id IN ('
                . 'SELECT id FROM audit_log WHERE level = :level AND occurred_on < :threshold '
                . 'AND action NOT IN (:exemptActions) '
                . 'ORDER BY id LIMIT :batch FOR UPDATE'
                . ')',
                $parameters,
                $types,
            );
            $removed += $deleted;
        } while ($deleted === $this->batchSize);

        return $removed;
    }

    /**
     * Runs after {@see drainLevel()} for the same threshold, so every row it can still match is one the
     * `DELETE` exempted. The `action` term is therefore redundant with the order of the two calls while both
     * run to completion, and is kept so the statement says what it clears rather than relying on that.
     *
     * The `ip`/`user_agent` term keeps an already-cleared row out of the lock set and out of the write, so a
     * daily run does not rewrite every evidence row it ever cleared.
     */
    private function clearExemptRequestMetadata(AuditRetentionThreshold $threshold): int
    {
        return (int) $this->sweepConnection->executeStatement(
            'UPDATE audit_log SET ip = NULL, user_agent = NULL WHERE id IN ('
            . 'SELECT id FROM audit_log WHERE level = :level AND occurred_on < :threshold '
            . 'AND action IN (:exemptActions) AND actor_erased = FALSE '
            . 'AND NOT (actor_type = :anonymous AND resource_erased) '
            . 'AND (ip IS NOT NULL OR user_agent IS NOT NULL) '
            . 'ORDER BY id FOR UPDATE'
            . ')',
            [
                'level' => $threshold->level->value,
                'threshold' => $threshold->deleteBefore,
                'exemptActions' => $threshold->exemptActions,
                'anonymous' => ActorType::ANONYMOUS->value,
            ],
            [
                'threshold' => Types::DATETIMETZ_IMMUTABLE,
                'exemptActions' => ArrayParameterType::STRING,
            ],
        );
    }
}
