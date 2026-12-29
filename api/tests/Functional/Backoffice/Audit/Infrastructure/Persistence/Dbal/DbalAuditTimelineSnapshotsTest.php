<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Backoffice\Audit\Infrastructure\Persistence\Dbal;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Erpify\Backoffice\Audit\Domain\AuditTimelineEntry;
use Erpify\Backoffice\Audit\Domain\Exception\AuditExportBusy;
use Erpify\Backoffice\Audit\Domain\Repository\AuditTimelineRepository;
use Erpify\Backoffice\Audit\Domain\Repository\AuditTimelineSnapshot;
use Erpify\Backoffice\Audit\Domain\Repository\AuditTimelineSnapshots;
use Erpify\Backoffice\Audit\Infrastructure\Persistence\Dbal\DbalAuditTimelineRepository;
use Erpify\Backoffice\Audit\Infrastructure\Persistence\Dbal\DbalAuditTimelineSnapshot;
use Erpify\Backoffice\Audit\Infrastructure\Persistence\Dbal\DbalAuditTimelineSnapshots;
use Erpify\Shared\Http\Infrastructure\Upload\RequestTimeLimit;
use Erpify\Shared\Search\Domain\Exception\UnknownSearchField;
use Erpify\Shared\Search\Domain\Filter;
use Erpify\Shared\Search\Domain\Filters;
use Erpify\Shared\Search\Domain\SearchCriteria;
use Erpify\Shared\Search\Domain\SortDirection;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Http\RecordingTimeLimit;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\Backoffice\Audit\Infrastructure\SeedsAuditTimelineRows;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 * @SuppressWarnings("PHPMD.TooManyPublicMethods")
 */
#[CoversClass(DbalAuditTimelineSnapshots::class)]
#[CoversClass(DbalAuditTimelineSnapshot::class)]
#[CoversClass(AuditExportBusy::class)]
final class DbalAuditTimelineSnapshotsTest extends KernelTestCase
{
    use SeatsAnOrganization;
    use SeedsAuditTimelineRows;

    private const string READER = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b';

    private Connection $connection;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->enterOrganization();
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
            $this->actions($this->service(AuditTimelineRepository::class)->search(
                FixedTenantContext::ORGANIZATION_ID,
                $this->criteria(),
            )->items),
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
        OwnerConnection::beside($this->connection)->executeStatement("DELETE FROM audit_log WHERE action = 'ROW_7'");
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

    /**
     * Its connection is not the shared one, so what tells the policies whose rows these are has to come with it. The
     * predicate is taken out of the question by asking for one organization's rows while another is in context.
     */
    #[Test]
    public function thePolicyOfTheTableHoldsTheSnapshotsOwnConnection(): void
    {
        $this->seedRows($this->connection, 3);
        $this->enterOrganization(FixedTenantContext::OTHER_ORGANIZATION_ID);

        $this->assertSame([], $this->walk($this->open()));

        $this->enterOrganization();

        $this->assertCount(3, $this->walk($this->open()));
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
            FixedTenantContext::ORGANIZATION_ID,
            new SearchCriteria(filters: new Filters(Filter::eq('ip', '127.0.0.1'))),
            self::READER,
        );

        try {
            $this->expectException(UnknownSearchField::class);
            $this->walkOnly($snapshot);
        } finally {
            $snapshot->close();
        }
    }

    #[Test]
    public function oneIdentityHoldsOneSnapshotUntilItCloses(): void
    {
        $first = $this->open();

        try {
            $refused = null;

            try {
                $this->open(openedBy: \strtoupper(self::READER));
            } catch (AuditExportBusy $auditExportBusy) {
                $refused = $auditExportBusy->getMessage();
            }

            $this->assertSame(AuditExportBusy::forIdentity()->getMessage(), $refused);
        } finally {
            $first->close();
        }

        $this->open()->close();
    }

    /** Whoever of its people opens it, so one organization never holds every place. */
    #[Test]
    public function oneOrganizationHoldsOneSnapshotAndLeavesTheOthersTheirs(): void
    {
        $first = $this->open(openedBy: 'reader-0');
        $other = null;

        try {
            $refused = null;

            try {
                $this->open(openedBy: 'reader-1');
            } catch (AuditExportBusy $auditExportBusy) {
                $refused = $auditExportBusy->getMessage();
            }

            $this->assertSame(AuditExportBusy::forOrganization()->getMessage(), $refused);
            $other = $this->open(openedBy: 'reader-1', organizationId: FixedTenantContext::OTHER_ORGANIZATION_ID);
        } finally {
            $first->close();
            $other?->close();
        }

        $this->open(openedBy: 'reader-1')->close();
    }

    #[Test]
    public function theDeploymentHoldsTwoSnapshotsWhoeverOpensThem(): void
    {
        $sessions = $this->openSnapshotSessions();
        $held = [];

        try {
            for ($reader = 0; $reader < DbalAuditTimelineSnapshots::MAX_CONCURRENT; ++$reader) {
                $held[] = $this->open(openedBy: 'reader-' . $reader, organizationId: Uuid::generate());
            }

            $refused = null;

            try {
                $this->open(openedBy: 'one-more');
            } catch (AuditExportBusy $auditExportBusy) {
                $refused = $auditExportBusy->getMessage();
            }

            $this->assertCount(2, $held);
            $this->assertSame(AuditExportBusy::forEveryone()->getMessage(), $refused);
            $this->assertSame($sessions + 2, $this->openSnapshotSessions(), 'a refusal leaves no session behind');
        } finally {
            foreach ($held as $snapshot) {
                $snapshot->close();
            }
        }

        $this->open(openedBy: 'one-more')->close();
    }

    #[Test]
    public function theServerEndsASnapshotThatOutlivesItsLimitAndGivesItsPlaceBack(): void
    {
        $this->seedRows($this->connection, 1);
        $snapshot = $this->snapshots(maxMilliseconds: 200)->open(
            FixedTenantContext::ORGANIZATION_ID,
            $this->criteria(),
            self::READER,
        );
        $ended = false;

        try {
            \usleep(500_000);
            $this->walkOnly($snapshot);
        } catch (DriverException) {
            $ended = true;
        }

        $this->open()->close();
        $snapshot->close();
        $this->assertTrue($ended);
    }

    /**
     * Another session holds the table, so whichever statement the snapshot sends first waits for ever.
     */
    #[Test]
    public function aStatementThatOutlivesItsLimitFails(): void
    {
        $holder = OwnerConnection::openBeside($this->connection);
        $snapshot = $this->snapshots(statementMilliseconds: 200)->open(
            FixedTenantContext::ORGANIZATION_ID,
            $this->criteria(),
            self::READER,
        );

        try {
            $holder->beginTransaction();
            $holder->executeStatement('LOCK TABLE audit_log IN ACCESS EXCLUSIVE MODE');
            $this->expectException(DriverException::class);
            $this->expectExceptionMessageIsOrContains('statement timeout');
            $this->walkOnly($snapshot);
        } finally {
            $snapshot->close();
            $holder->close();
        }
    }

    /**
     * What `contains` matches is read before the rows are. Read outside the snapshot, it would not name an action whose
     * rows went meanwhile, and the second walk of an export would send fewer rows than the first one counted.
     */
    #[Test]
    public function whatAContainsMatchesIsReadInTheSnapshotToo(): void
    {
        $this->seedRows($this->connection, 3);
        $snapshot = $this->snapshots()->open(
            FixedTenantContext::ORGANIZATION_ID,
            new SearchCriteria(filters: new Filters(
                Filter::eq('correlationId', self::CORRELATION_ID),
                Filter::contains('action', 'row_'),
            )),
            self::READER,
        );
        $before = $this->walkOnly($snapshot);

        $this->deleteSeededRows($this->connection);

        $this->assertSame(['ROW_3', 'ROW_2', 'ROW_1'], $before);
        $this->assertSame($before, $this->walk($snapshot));
    }

    #[Test]
    public function phpsTimeLimitIsRestartedForEveryPage(): void
    {
        $this->seedRows($this->connection, 205);
        $timeLimit = new RecordingTimeLimit();
        $snapshot = $this->snapshots($timeLimit)->open(
            FixedTenantContext::ORGANIZATION_ID,
            $this->criteria(),
            self::READER,
        );
        $this->walk($snapshot);

        $this->assertSame(\array_fill(0, 3, DbalAuditTimelineSnapshot::PAGE_BUDGET_SECONDS), $timeLimit->armed());
    }

    private function snapshots(
        ?RequestTimeLimit $timeLimit = null,
        int $maxMilliseconds = 60_000,
        int $statementMilliseconds = 30_000,
    ): DbalAuditTimelineSnapshots {
        return new DbalAuditTimelineSnapshots(
            $this->connection,
            $this->service(DbalAuditTimelineRepository::class),
            $timeLimit ?? new RecordingTimeLimit(),
            $maxMilliseconds,
            $statementMilliseconds,
        );
    }

    private function open(
        ?SortDirection $direction = null,
        string $openedBy = self::READER,
        string $organizationId = FixedTenantContext::ORGANIZATION_ID,
    ): AuditTimelineSnapshot {
        return $this->service(AuditTimelineSnapshots::class)->open(
            $organizationId,
            $this->criteria($direction),
            $openedBy,
        );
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
