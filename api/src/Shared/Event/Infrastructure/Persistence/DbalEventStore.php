<?php

declare(strict_types=1);

namespace Erpify\Shared\Event\Infrastructure\Persistence;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Erpify\Shared\Event\Application\DomainEventSerializer;
use Erpify\Shared\Event\Application\EventStore;
use Erpify\Shared\Event\Application\StoredEvent;
use Erpify\Shared\Event\Domain\DomainEvent;
use Erpify\Shared\Event\Domain\Exception\CorruptEventStoreRow;
use Erpify\Shared\Event\Domain\OrganizationDomainEvent;
use Erpify\Shared\Tenancy\Infrastructure\Dbal\RowSecurityOrganization;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * {@link EventStore} on the permanent `event_store` table — append-only, with a closed set of sanctioned mutations,
 * of which the GDPR erasure ({@see DbalEventStoreSubjectAnonymiser}) is the only one today — via plain DBAL on the
 * **default** connection, so {@see append()} joins the use-case write transaction (aggregate row + this row + outbox
 * commit atomically). It is a log of infrastructure with no domain invariants and no ORM entity — the `IDENTITY`
 * sequence and the `aggregate_version` sub-select sit outside the ORM unit of work (ADR D4). `tenant_id` is the
 * organization of an {@see OrganizationDomainEvent} and `NULL` for an event that belongs to none; `payload` carries
 * the event's primitives and `metadata` the serializer's envelope metadata (the publisher's correlation id), and both
 * are always written as a JSON object, `{}` when empty — PHP encodes an empty array as `[]`, a JSON array in a column
 * every reader treats as an object. The coercion is top-level only, so a nested value keeps whatever shape it
 * carries; it changes nothing a reader of {@see stream()} sees for a nested value. On the way back in the top level
 * is held to an object (an empty list from before the coercion aside): any other JSON root is refused as a corrupt
 * row.
 *
 * `aggregate_version` is `MAX+1` over the stream at insert time. **With no organization it is informative**: most
 * publishers hold no lock on the aggregate they publish for, and the stream UNIQUE spans `tenant_id`, whose nulls
 * PostgreSQL compares as distinct, so two concurrent appends may record the same version. **With one the UNIQUE is
 * live**, and the second of two concurrent appends would abort its transaction, so {@see append()} takes them in turn:
 * the versions of such a stream are 1, 2, 3… with none repeated.
 *
 * The table's row-level security policy shows an organization its events and nobody those of nobody. {@see append()}
 * writes an event of an organization only while the connection acts for that organization. {@see stream()} is the one
 * reader of the events of every organization, because a projection has one checkpoint for all of them, and it stops
 * short of any event another transaction may still commit below ({@see DbalEventLogBound}).
 */
#[AsAlias(EventStore::class)]
final readonly class DbalEventStore implements EventStore
{
    private const int JSON_MAX_DEPTH = 512;

    private DbalEventLogBound $bound;

    public function __construct(
        private Connection $connection,
        private DomainEventSerializer $serializer,
        private RowSecurityOrganization $rowSecurity,
    ) {
        // Over the same connection: the floor of an event is held by the transaction that inserts it.
        $this->bound = new DbalEventLogBound($connection);
    }

    #[Override]
    public function append(DomainEvent $event): void
    {
        if (!$event instanceof OrganizationDomainEvent) {
            $row = $this->rowOf($event);
            // The policy shows a stream of nobody to whoever has proven its id, and the version is read off it.
            $this->rowSecurity->provenBy(
                $event->aggregateId(),
                fn () => $this->insert('tenant_id IS NULL', [...$row, 'tenant_id' => null]),
            );

            return;
        }

        // Inside the caller's transaction the lock needs no savepoint of its own, which would be two more round trips.
        if ($this->connection->isTransactionActive()) {
            $this->appendInTurn($event);

            return;
        }

        $this->connection->transactional(fn () => $this->appendInTurn($event));
    }

    private function appendInTurn(OrganizationDomainEvent $event): void
    {
        $this->takeTurnOnTheStream($event->aggregateId());
        $this->insert(
            'tenant_id = CAST(:tenant_id AS UUID)',
            [...$this->rowOf($event), 'tenant_id' => $event->organizationId()],
        );
    }

    /**
     * aggregate_version = MAX(version)+1 per (tenant_id, aggregate_id) (see the class docblock).
     * `sequence`/identity is assigned by the database.
     *
     * ON CONFLICT (event_id) DO NOTHING makes a re-append a silent no-op: the persist middleware
     * also runs when the worker re-dispatches the message on consume, and at-least-once redelivery
     * can replay it — neither must write a second row nor abort the surrounding transaction.
     *
     * @param string               $owner whose stream it is, compared so that an index answers it: `IS NOT DISTINCT
     *                                    FROM`, which would serve both, is one no index of PostgreSQL does
     * @param array<string, mixed> $row
     */
    private function insert(string $owner, array $row): void
    {
        $this->connection->executeStatement(
            'INSERT INTO event_store '
            . '(event_id, aggregate_id, aggregate_type, aggregate_version, event_name, event_version, '
            . 'payload, metadata, tenant_id, occurred_on, recorded_on) '
            . 'SELECT CAST(:event_id AS UUID), CAST(:aggregate_id AS UUID), :aggregate_type, '
            . 'stream.version, :event_name, CAST(:event_version AS SMALLINT), '
            . 'CAST(:payload AS JSONB), CAST(:metadata AS JSONB), CAST(:tenant_id AS UUID), '
            . 'CAST(:occurred_on AS TIMESTAMPTZ), clock_timestamp() '
            . 'FROM (SELECT COALESCE(MAX(aggregate_version), 0) + 1 AS version FROM event_store '
            . 'WHERE aggregate_id = CAST(:aggregate_id AS UUID) AND ' . $owner . ') stream '
            . 'CROSS JOIN ' . DbalEventLogBound::HOLD . ' floor'
            . ' ON CONFLICT (event_id) DO NOTHING',
            $row,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function rowOf(DomainEvent $event): array
    {
        $envelope = $this->serializer->serialize($event);

        return [
            'event_id' => $event->eventId(),
            'aggregate_id' => $event->aggregateId(),
            'aggregate_type' => $event::aggregateType(),
            'event_name' => $event::eventName(),
            'event_version' => $event::eventVersion(),
            'payload' => $this->encodeObject($envelope['payload']),
            'metadata' => $this->encodeObject($envelope['metadata']),
            'occurred_on' => $event->occurredOn()->format('Y-m-d H:i:s.uP'),
        ];
    }

    /**
     * Held to the end of the outermost transaction, the caller's when it has one, and taken in a statement of its
     * own: the insert then runs on a snapshot that sees the version the previous writer committed.
     */
    private function takeTurnOnTheStream(string $aggregateId): void
    {
        $this->connection->executeStatement(
            'SELECT pg_advisory_xact_lock(hashtextextended(:stream, 0))',
            ['stream' => 'event-stream:' . \strtolower($aggregateId)],
        );
    }

    #[Override]
    public function stream(int $afterSequence, array $eventNames, int $limit): iterable
    {
        if ([] === $eventNames) {
            return;
        }

        $bound = $this->bound->read();

        if ($bound <= $afterSequence) {
            return;
        }

        $read = fn (): array => $this->connection->fetchAllAssociative(
            'SELECT sequence, event_id, aggregate_id, aggregate_type, aggregate_version, event_name, '
            . 'event_version, payload, metadata, tenant_id, occurred_on, recorded_on '
            . 'FROM event_store '
            . 'WHERE sequence > :after AND sequence <= :bound AND event_name IN (:names) '
            . 'ORDER BY sequence ASC LIMIT :limit',
            ['after' => $afterSequence, 'bound' => $bound, 'names' => $eventNames, 'limit' => $limit],
            [
                'after' => Types::BIGINT,
                'bound' => Types::BIGINT,
                'names' => ArrayParameterType::STRING,
                'limit' => Types::INTEGER,
            ],
        );

        // The whole page is read before anything is handed on, so what the caller does with an event has no such reach.
        foreach ($this->rowSecurity->projecting($eventNames, $read) as $row) {
            yield $this->toStoredEvent($row);
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    private function toStoredEvent(array $row): StoredEvent
    {
        $sequence = $this->intField($row, 'sequence');

        return new StoredEvent(
            $sequence,
            $this->stringField($row, 'event_id'),
            $this->stringField($row, 'aggregate_id'),
            $this->stringField($row, 'aggregate_type'),
            $this->intField($row, 'aggregate_version'),
            $this->stringField($row, 'event_name'),
            $this->intField($row, 'event_version'),
            $this->decode('payload', $sequence, $row['payload'] ?? null),
            $this->decode('metadata', $sequence, $row['metadata'] ?? null),
            $this->nullableStringField($row, 'tenant_id'),
            $this->stringField($row, 'occurred_on'),
            $this->stringField($row, 'recorded_on'),
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function intField(array $row, string $key): int
    {
        $value = $row[$key] ?? null;

        if (!\is_numeric($value)) {
            throw CorruptEventStoreRow::nonNumericColumn($key);
        }

        return (int) $value;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function stringField(array $row, string $key): string
    {
        $value = $row[$key] ?? null;

        return \is_scalar($value) ? (string) $value : '';
    }

    /**
     * @param array<string, mixed> $row
     */
    private function nullableStringField(array $row, string $key): ?string
    {
        $value = $row[$key] ?? null;

        return \is_scalar($value) ? (string) $value : null;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function encodeObject(array $data): string
    {
        return \json_encode((object) $data, JSON_THROW_ON_ERROR);
    }

    /**
     * Both JSON columns are written as an object (see {@see encodeObject()}) and constrained in the database, so
     * any other root is a corrupt row: a scalar or `null` would otherwise decode to an empty body the
     * payload-less events never inspect, and a list to a map keyed `'0'`, `'1'`. The one exception is the empty
     * list `[]`, which rows written before the writer's object coercion still hold and which ADR D4 accepts
     * without a backfill. The root is read off the text because PHP's associative decode cannot tell `[]` from
     * `{}`, and `jsonb` renders an object with no leading whitespace.
     *
     * @return array<string, mixed>
     */
    private function decode(string $column, int $sequence, mixed $json): array
    {
        if (!\is_string($json)) {
            throw CorruptEventStoreRow::nonObjectColumn($column, $sequence);
        }

        $decoded = \json_decode($json, true, self::JSON_MAX_DEPTH, JSON_THROW_ON_ERROR);

        if (!\is_array($decoded) || ([] !== $decoded && !\str_starts_with(\ltrim($json), '{'))) {
            throw CorruptEventStoreRow::nonObjectColumn($column, $sequence);
        }

        $result = [];

        foreach ($decoded as $key => $value) {
            $result[(string) $key] = $value;
        }

        return $result;
    }
}
