<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Backoffice\Audit\Infrastructure\Persistence\Dbal;

use Doctrine\DBAL\Connection;
use Erpify\Backoffice\Audit\Domain\AuditTimelineEntry;
use Erpify\Backoffice\Audit\Domain\Repository\AuditTimelineRepository;
use Erpify\Backoffice\Audit\Domain\Repository\AuditTimelineSnapshot;
use Erpify\Backoffice\Audit\Domain\Repository\AuditTimelineSnapshots;
use Erpify\Backoffice\Audit\Infrastructure\Persistence\Dbal\DbalAuditTimelineSnapshot;
use Erpify\Backoffice\Audit\Infrastructure\Persistence\Dbal\DbalAuditTimelineSnapshots;
use Erpify\Shared\Search\Domain\Exception\UnknownSearchField;
use Erpify\Shared\Search\Domain\Filter;
use Erpify\Shared\Search\Domain\Filters;
use Erpify\Shared\Search\Domain\SearchCriteria;
use Erpify\Shared\Search\Domain\SortDirection;
use Erpify\Tests\Functional\Backoffice\Audit\Infrastructure\SeedsAuditTimelineRows;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(DbalAuditTimelineSnapshots::class)]
#[CoversClass(DbalAuditTimelineSnapshot::class)]
final class DbalAuditTimelineSnapshotsTest extends KernelTestCase
{
    use SeedsAuditTimelineRows;

    private Connection $connection;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = $this->service(Connection::class);
        $this->deleteSeededRows($this->connection);
    }

    protected function tearDown(): void
    {
        $this->deleteSeededRows($this->connection);
        parent::tearDown();
    }

    #[Test]
    public function itWalksPastOnePageInTheListingsOwnOrder(): void
    {
        $this->seedRows($this->connection, 205);

        $newestFirst = $this->walk($this->open());
        $this->assertCount(205, $newestFirst);
        $this->assertSame(['ROW_205', 'ROW_204'], \array_slice($newestFirst, 0, 2));
        $this->assertSame('ROW_1', $newestFirst[204]);
        $this->assertSame(
            \array_reverse($newestFirst),
            $this->walk($this->open(SortDirection::ASC)),
        );
        $this->assertSame(
            $this->actions($this->service(AuditTimelineRepository::class)->search($this->criteria())->items),
            \array_slice($newestFirst, 0, SearchCriteria::DEFAULT_LIMIT),
        );
    }

    #[Test]
    public function rowsWrittenErasedOrPrunedMeanwhileDoNotReachAnOpenSnapshot(): void
    {
        $this->seedRows($this->connection, 150);
        $snapshot = $this->open();

        $before = \iterator_to_array($snapshot->entries(), false);
        $this->seedRows($this->connection, 5, from: 1000);
        $this->connection->executeStatement("DELETE FROM audit_log WHERE action = 'ROW_7'");
        $this->connection->executeStatement(
            'UPDATE audit_log SET actor_erased = TRUE WHERE correlation_id = CAST(:correlation AS UUID)',
            ['correlation' => self::CORRELATION_ID],
        );
        $after = \iterator_to_array($snapshot->entries(), false);
        $snapshot->close();

        $this->assertCount(150, $before);
        $this->assertSame(\serialize($before), \serialize($after));
        $this->assertCount(154, $this->walk($this->open()), 'a later snapshot sees the table as it now is');
    }

    #[Test]
    public function itHoldsNoTransactionOnTheSharedConnectionAndLeavesNoSessionBehind(): void
    {
        $this->seedRows($this->connection, 1);
        $sessions = $this->openSnapshotSessions();
        $snapshot = $this->open();
        $this->walkOnly($snapshot);

        $this->assertFalse($this->connection->isTransactionActive());
        $this->assertSame($sessions + 1, $this->openSnapshotSessions());

        $snapshot->close();
        $this->assertSame($sessions, $this->openSnapshotSessions());
    }

    #[Test]
    public function aFilterTheListingRefusesIsRefusedHere(): void
    {
        $snapshot = $this->service(AuditTimelineSnapshots::class)->open(
            new SearchCriteria(filters: new Filters(Filter::eq('ip', '127.0.0.1'))),
        );

        try {
            $this->expectException(UnknownSearchField::class);
            $this->walkOnly($snapshot);
        } finally {
            $snapshot->close();
        }
    }

    private function open(?SortDirection $direction = null): AuditTimelineSnapshot
    {
        return $this->service(AuditTimelineSnapshots::class)->open($this->criteria($direction));
    }

    private function criteria(?SortDirection $direction = null): SearchCriteria
    {
        return new SearchCriteria(
            filters: new Filters(Filter::eq('correlationId', self::CORRELATION_ID)),
            direction: $direction,
        );
    }

    /**
     * @return list<string>
     */
    private function walk(AuditTimelineSnapshot $snapshot): array
    {
        try {
            return $this->walkOnly($snapshot);
        } finally {
            $snapshot->close();
        }
    }

    /**
     * @return list<string>
     */
    private function walkOnly(AuditTimelineSnapshot $snapshot): array
    {
        return $this->actions($snapshot->entries());
    }

    /**
     * @param iterable<AuditTimelineEntry> $entries
     *
     * @return list<string>
     */
    private function actions(iterable $entries): array
    {
        $actions = [];

        foreach ($entries as $entry) {
            $actions[] = $entry->action;
        }

        return $actions;
    }

    private function openSnapshotSessions(): int
    {
        $count = $this->connection->fetchOne(
            'SELECT count(*) FROM pg_stat_activity WHERE datname = current_database() '
            . "AND state = 'idle in transaction'",
        );
        $this->assertIsNumeric($count);

        return (int) $count;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id
     *
     * @return T
     */
    private function service(string $id): object
    {
        $service = self::getContainer()->get($id);
        $this->assertInstanceOf($id, $service);

        return $service;
    }
}
