<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Backoffice\Audit;

use Doctrine\DBAL\Connection;
use Erpify\Backoffice\Audit\Domain\Repository\AuditTimelineRepository;
use Erpify\Backoffice\Audit\Infrastructure\Persistence\Dbal\AuditTimelineFilterApplier;
use Erpify\Backoffice\Audit\Infrastructure\Persistence\Dbal\AuditTimelineKeysetPaginator;
use Erpify\Backoffice\Audit\Infrastructure\Persistence\Dbal\DbalAuditTimelineRepository;
use Erpify\Shared\Search\Domain\Filter;
use Erpify\Shared\Search\Domain\Filters;
use Erpify\Shared\Search\Domain\SearchCriteria;
use Erpify\Shared\Search\Infrastructure\Persistence\Keyset\CursorCodec;
use Erpify\Shared\Search\Infrastructure\Persistence\Keyset\KeysetPaginator;
use Erpify\Tests\Support\Database\OwnerConnection;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Asks the planner whether one record's change history — the timeline filtered by `resourceType`, `resourceId`
 * and the `change` level — reads `audit_log_resource_idx` instead of walking the whole timeline, on its first
 * page and on the page a "load more" asks for.
 *
 * A record's history is the rare case by construction: a handful of rows among every other record's, and usually
 * old ones, so reaching them through `(occurred_on, id)` means reading and discarding everything written since.
 * The page is right either way, which is why nothing behavioural notices the index going. The population is shaped
 * to make the walk the expensive plan: many records of the same type written recently, and one record whose few
 * rows are all older than them, `ANALYZE`d, because a plan asserted over ambient data is a property of the data.
 * The rows live in a transaction that is rolled back.
 *
 * The statements are the repository's own: both pages are read through {@see AuditTimelineRepository} over a
 * connection that records what it is asked to run ({@see StatementRecordingConnection}), and that text, with its
 * bound values, is what the planner is asked about. A statement restated here would keep passing after the
 * paginator changed shape.
 *
 * @internal
 */
#[CoversNothing]
final class AuditTimelineRecordPlanFunctionalTest extends KernelTestCase
{
    private const int OTHER_ROWS = 30000;

    private const int OTHER_RECORDS = 3000;

    private const int RECORD_ROWS = 40;

    private const int PAGE_SIZE = 10;

    private const string RECORD_ID = '0190a001-0000-7000-8000-00000000b001';

    #[Test]
    public function bothPagesOfOneRecordsHistoryAreServedFromTheResourceIndex(): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        $this->assertInstanceOf(Connection::class, $connection);

        $connection->beginTransaction();

        try {
            $this->seed($connection);
            [$firstPage, $continuation] = $this->statementsOfTheFirstTwoPages($connection);

            $firstPlan = $this->planOf($connection, $firstPage);
            $continuationPlan = $this->planOf($connection, $continuation);
        } finally {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
        }

        $this->assertStringContainsString(
            '(a.occurred_on, a.id) <',
            $continuation->sql,
            'The second statement is not the keyset continuation this test means to ask about.',
        );

        foreach (['first page' => $firstPlan, 'continuation' => $continuationPlan] as $page => $plan) {
            $this->assertStringContainsString(
                'audit_log_resource_idx',
                $plan,
                \sprintf(
                    "The %s of one record's history no longer reads the resource index, so it walks the whole "
                    . 'timeline and discards every other record. Plan: %s',
                    $page,
                    $plan,
                ),
            );
            $this->assertStringNotContainsString(
                '"Seq Scan"',
                $plan,
                \sprintf("The %s of one record's history reads `audit_log` sequentially. Plan: %s", $page, $plan),
            );
        }
    }

    /**
     * Reads the record's first page and the one after it through the repository, and returns the two statements
     * it sent, in order.
     *
     * @return array{RecordedStatement, RecordedStatement}
     */
    private function statementsOfTheFirstTwoPages(Connection $connection): array
    {
        $recording = StatementRecordingConnection::over($connection);
        $repository = new DbalAuditTimelineRepository(
            $recording,
            new AuditTimelineKeysetPaginator(
                new AuditTimelineFilterApplier(),
                new KeysetPaginator(new CursorCodec('audit-timeline-record-plan-test-secret')),
            ),
        );
        $filters = new Filters(
            Filter::eq('resourceType', 'PlanTestRecord'),
            Filter::eq('resourceId', self::RECORD_ID),
            Filter::eq('level', 'change'),
        );

        $first = $repository->search(new SearchCriteria(limit: self::PAGE_SIZE, filters: $filters));
        $this->assertCount(self::PAGE_SIZE, $first->items);
        $this->assertNotNull($first->nextCursor);
        $second = $repository->search(
            new SearchCriteria(cursor: $first->nextCursor, limit: self::PAGE_SIZE, filters: $filters),
        );
        $this->assertCount(self::PAGE_SIZE, $second->items);

        $statements = $recording->statements();
        $this->assertCount(2, $statements, 'Two pages are expected to be two statements.');

        return [$statements[0], $statements[1]];
    }

    /**
     * The plan of a statement as the repository sent it: same text, same bound values, same types.
     */
    private function planOf(Connection $connection, RecordedStatement $statement): string
    {
        $plan = $connection->fetchOne(
            'EXPLAIN (FORMAT JSON) ' . $statement->sql,
            $statement->params,
            $statement->types,
        );
        $this->assertIsString($plan);

        return $plan;
    }

    private function seed(Connection $connection): void
    {
        $columns = 'INSERT INTO audit_log (id, level, action, actor_type, actor_id, correlation_id, resource_type, '
            . "resource_id, metadata, occurred_on) SELECT gen_random_uuid(), 'change', 'PLAN_TEST_UPDATED', 'user', "
            . "gen_random_uuid(), gen_random_uuid(), 'PlanTestRecord', ";

        // Every other record of the type, ten rows each and all of them recent.
        $connection->executeStatement(
            $columns . 'CAST(md5(CAST(g % ' . self::OTHER_RECORDS . " AS TEXT)) AS UUID), '{}'::jsonb, "
            . "now() - (g * interval '30 seconds') FROM generate_series(1, " . self::OTHER_ROWS . ') g',
        );
        // The record asked about: few rows, all older than the rest, so the timeline reaches them last.
        $connection->executeStatement(
            $columns . "CAST('" . self::RECORD_ID . "' AS UUID), '{}'::jsonb, "
            . "now() - interval '3 years' - (g * interval '1 day') "
            . 'FROM generate_series(1, ' . self::RECORD_ROWS . ') g',
        );
        OwnerConnection::letAnalyze($connection, 'audit_log');
    }
}
