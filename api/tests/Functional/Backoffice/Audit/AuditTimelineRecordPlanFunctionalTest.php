<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Backoffice\Audit;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Asks the planner whether one record's change history — the timeline filtered by `resourceType`, `resourceId`
 * and the `change` level — reads `audit_log_resource_idx` instead of walking the whole timeline.
 *
 * A record's history is the rare case by construction: a handful of rows among every other record's, and usually
 * old ones, so reaching them through `(occurred_on, id)` means reading and discarding everything written since.
 * The page is right either way, which is why nothing behavioural notices the index going. The population is shaped
 * to make the walk the expensive plan: many records of the same type written recently, and one record whose few
 * rows are all older than them, `ANALYZE`d, because a plan asserted over ambient data is a property of the data.
 * The rows live in a transaction that is rolled back.
 *
 * The statement restates the shape the keyset paginator emits for those three equality filters; it does not run
 * the paginator.
 *
 * @internal
 */
#[CoversNothing]
final class AuditTimelineRecordPlanFunctionalTest extends KernelTestCase
{
    private const int OTHER_ROWS = 30000;

    private const int OTHER_RECORDS = 3000;

    private const int RECORD_ROWS = 40;

    private const string RECORD_ID = '0190a001-0000-7000-8000-00000000b001';

    #[Test]
    public function oneRecordsHistoryIsServedFromTheResourceIndexAndNeverByWalkingTheTimeline(): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        $this->assertInstanceOf(Connection::class, $connection);

        $connection->beginTransaction();

        try {
            $this->seed($connection);

            $plan = $connection->fetchOne(
                'EXPLAIN (FORMAT JSON) SELECT a.id, a.occurred_on FROM audit_log a '
                . 'WHERE a.resource_type = :type AND a.resource_id = CAST(:id AS UUID) AND a.level = :level '
                . 'ORDER BY a.occurred_on DESC, a.id DESC LIMIT 11',
                ['type' => 'PlanTestRecord', 'id' => self::RECORD_ID, 'level' => 'change'],
            );
        } finally {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
        }

        $this->assertIsString($plan);
        $this->assertStringContainsString(
            'audit_log_resource_idx',
            $plan,
            'The timeline filtered to one record no longer reads the resource index, so a record history walks '
            . 'the whole timeline and discards every other record. Plan: ' . $plan,
        );
        $this->assertStringNotContainsString(
            '"Seq Scan"',
            $plan,
            'The timeline filtered to one record reads `audit_log` sequentially. Plan: ' . $plan,
        );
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
        $connection->executeStatement('ANALYZE audit_log');
    }
}
