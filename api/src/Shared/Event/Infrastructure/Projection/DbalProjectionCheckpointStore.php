<?php

declare(strict_types=1);

namespace Erpify\Shared\Event\Infrastructure\Projection;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Erpify\Shared\Event\Application\ProjectionCheckpointStore;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * {@link ProjectionCheckpointStore} on the `projection_checkpoint` table via the default DBAL
 * connection, so the checkpoint advance commits in the same transaction as the read-model writes.
 */
#[AsAlias(ProjectionCheckpointStore::class)]
final readonly class DbalProjectionCheckpointStore implements ProjectionCheckpointStore
{
    /** Held while a row is created: an insert that meets another's waits for it, and the tick may not wait. */
    private const string CREATION = 'projection-checkpoint-creation:';

    private const string THERE = 'SELECT 1 FROM projection_checkpoint WHERE name = :name';

    /** What a lock says so as not to wait for whoever has the row. */
    private const string OR_NOT_AT_ALL = ' SKIP LOCKED';

    public function __construct(private Connection $connection)
    {
    }

    #[Override]
    public function lockAndRead(string $name): int
    {
        $last = $this->heldRow($name);

        if (null === $last) {
            $this->connection->executeStatement(
                'SELECT pg_advisory_xact_lock(hashtextextended(:creation, 0))',
                ['creation' => self::CREATION . $name],
            );
            $last = $this->created($name) ?? 0;
        }

        return $last;
    }

    #[Override]
    public function lockAndReadIfFree(string $name): ?int
    {
        $last = $this->heldRow($name, self::OR_NOT_AT_ALL);

        if (null !== $last || false !== $this->connection->fetchOne(self::THERE, ['name' => $name])) {
            return $last;
        }

        $mine = $this->connection->fetchOne(
            'SELECT pg_try_advisory_xact_lock(hashtextextended(:creation, 0))',
            ['creation' => self::CREATION . $name],
        );

        // Somebody may have created it since it was looked for, and somebody else may hold it by now.
        return true === $mine ? $this->created($name, self::OR_NOT_AT_ALL) : null;
    }

    #[Override]
    public function advance(string $name, int $sequence): void
    {
        $this->connection->executeStatement(
            'UPDATE projection_checkpoint SET last_sequence = :sequence, updated_at = now() WHERE name = :name',
            ['name' => $name, 'sequence' => $sequence],
            ['sequence' => Types::BIGINT],
        );
    }

    #[Override]
    public function reset(string $name): void
    {
        $this->lockAndRead($name);
        $this->connection->executeStatement(
            'UPDATE projection_checkpoint SET last_sequence = 0, updated_at = now() WHERE name = :name',
            ['name' => $name],
        );
    }

    private function created(string $name, string $otherwise = ''): ?int
    {
        $this->connection->executeStatement(
            'INSERT INTO projection_checkpoint (name, last_sequence, updated_at) VALUES (:name, 0, now()) '
            . 'ON CONFLICT (name) DO NOTHING',
            ['name' => $name],
        );

        return $this->heldRow($name, $otherwise);
    }

    private function heldRow(string $name, string $otherwise = ''): ?int
    {
        $last = $this->connection->fetchOne(
            'SELECT last_sequence FROM projection_checkpoint WHERE name = :name FOR UPDATE' . $otherwise,
            ['name' => $name],
        );

        return \is_numeric($last) ? (int) $last : null;
    }
}
