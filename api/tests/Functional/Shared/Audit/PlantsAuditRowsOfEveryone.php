<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Audit;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Support\Database\OwnerConnection;

/**
 * Commits the same audit row once for each kind of holder: an organization, another, and nobody. The owner plants and
 * reads them, so what a test asserts is what the table holds and not what a policy lets through.
 *
 * @phpstan-require-extends \Symfony\Bundle\FrameworkBundle\Test\KernelTestCase
 */
trait PlantsAuditRowsOfEveryone
{
    /** @var list<string> */
    private array $planted = [];

    /**
     * @param array<string, bool|string|null> $columns
     *
     * @return array{mine: string, theirs: string, nobodys: string} the ids, by who holds the row
     */
    private function plantOneOfEach(array $columns): array
    {
        $rows = ['mine' => Uuid::generate(), 'theirs' => Uuid::generate(), 'nobodys' => Uuid::generate()];
        $holders = [
            'mine' => FixedTenantContext::ORGANIZATION_ID,
            'theirs' => FixedTenantContext::OTHER_ORGANIZATION_ID,
            'nobodys' => null,
        ];

        foreach ($rows as $holder => $id) {
            if (null !== $holders[$holder]) {
                $this->owner()->executeStatement(
                    "INSERT INTO organization (id, name, created_at, updated_at) VALUES (?, 'Audit', now(), now()) "
                    . 'ON CONFLICT (id) DO NOTHING',
                    [$holders[$holder]],
                );
            }

            $this->owner()->insert('audit_log', [
                'id' => $id,
                'organization_id' => $holders[$holder],
                'level' => 'security',
                'action' => 'PLANTED',
                'actor_type' => 'system',
                'correlation_id' => Uuid::generate(),
                'metadata' => '{}',
                'occurred_on' => (new DateTimeImmutable('2026-07-01T10:00:00+00:00'))->format('Y-m-d H:i:sP'),
                ...$columns,
            ]);
            $this->planted[] = $id;
        }

        return $rows;
    }

    /**
     * @param array<string, string> $rows
     *
     * @return array<string, mixed> the column of each row, by who holds it, or `false` where it is gone
     */
    private function columnOf(array $rows, string $column): array
    {
        return \array_map(
            fn (string $id): mixed => $this->owner()->fetchOne(
                \sprintf('SELECT %s::text FROM audit_log WHERE id = ?', $column),
                [$id],
            ),
            $rows,
        );
    }

    private function removeThePlanted(): void
    {
        foreach ($this->planted as $id) {
            $this->owner()->delete('audit_log', ['id' => $id]);
        }
    }

    private function owner(): Connection
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);

        return OwnerConnection::beside($connection);
    }
}
