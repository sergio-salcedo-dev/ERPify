<?php

declare(strict_types=1);

namespace Erpify\Shared\Audit\Infrastructure\Persistence;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Erpify\Shared\Audit\Application\CorrelatedErasureEntries;
use Erpify\Shared\Audit\Domain\AuditErasureEvidence;
use Erpify\Shared\Images\Domain\Event\ImageDeletionRequested;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * {@see CorrelatedErasureEntries} via plain DBAL, on the sweep connection: its answer is a count whose expected value
 * is zero, and on the application's connection it would be zero whatever the rows of each organization hold.
 *
 * **`audit_log`.** Both flags are raised only by an erasure pass, in the statement that clears the column, and a row
 * nobody was identified on keeps both at `false`, so the predicate matches no legitimate row at any instant. It is a
 * full scan, run once a day and on an operator's request: a partial index would cost every audit write to serve a
 * query whose expected answer is zero.
 *
 * **`event_store`.** No column marks a rewritten row, but the evidence of each erasure holds the pseudonym it wrote
 * and is never pruned, and a pseudonym is a fresh UUID, so a row naming one was rewritten. One that is itself the
 * correlation id stands where the person's own id was, and joins to no log. The two branches are a
 * `UNION` so that each is answered by an index: the pseudonyms through the same expressions the erasure's own
 * predicate uses, the declared events through their name.
 */
#[AsAlias(CorrelatedErasureEntries::class)]
final readonly class DbalCorrelatedErasureEntries implements CorrelatedErasureEntries
{
    /**
     * Every event declared {@see \Erpify\Shared\Event\Domain\StoredUncorrelated}.
     */
    public const array UNCORRELATED_EVENTS = [ImageDeletionRequested::class];

    public function __construct(
        #[Autowire(service: 'doctrine.dbal.sweep_connection')]
        private Connection $sweepConnection,
    ) {
    }

    #[Override]
    public function auditRows(): int
    {
        return $this->count(
            'SELECT COUNT(*) FROM audit_log WHERE correlation_id IS NOT NULL '
            . 'AND (actor_erased OR resource_erased OR action IN (:evidence))',
            ['evidence' => AuditErasureEvidence::ACTIONS],
        );
    }

    #[Override]
    public function eventRows(): int
    {
        return $this->count(
            'SELECT COUNT(*) FROM ('
            . 'SELECT e.sequence FROM ('
            . "SELECT DISTINCT CAST(metadata->>'anonymized_actor_id' AS UUID) AS id FROM audit_log "
            . 'WHERE action = :erasure) pseudonym '
            . 'JOIN event_store e ON e.aggregate_id = pseudonym.id '
            . 'OR event_store_uuids(e.payload) @> ARRAY[pseudonym.id] '
            . 'OR event_store_uuids(e.metadata) @> ARRAY[pseudonym.id] '
            . "WHERE e.metadata->>'correlation_id' IS DISTINCT FROM pseudonym.id::text "
            . "AND jsonb_exists(e.metadata, 'correlation_id') "
            . 'UNION '
            . 'SELECT sequence FROM event_store '
            . "WHERE event_name IN (:events) AND jsonb_exists(metadata, 'correlation_id')"
            . ') correlated',
            [
                'erasure' => AuditErasureEvidence::ACTOR_TRAIL_ERASED,
                'events' => \array_map(
                    static fn (string $event): string => $event::eventName(),
                    self::UNCORRELATED_EVENTS,
                ),
            ],
        );
    }

    /**
     * @param array<string, list<string>|string> $parameters
     */
    private function count(string $sql, array $parameters): int
    {
        $types = \array_map(
            static fn (): ArrayParameterType => ArrayParameterType::STRING,
            \array_filter($parameters, \is_array(...)),
        );
        $count = $this->sweepConnection->fetchOne($sql, $parameters, $types);

        return \is_numeric($count) ? (int) $count : 0;
    }
}
