<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Backoffice\Audit;

use Doctrine\DBAL\Connection;
use Erpify\Backoffice\Audit\Infrastructure\Persistence\Dbal\AuditTimelineFilterApplier;
use Erpify\Backoffice\Audit\Infrastructure\Persistence\Dbal\AuditTimelineKeysetPaginator;
use Erpify\Backoffice\Audit\Infrastructure\Persistence\Dbal\DbalAuditTimelineRepository;
use Erpify\Backoffice\Audit\Infrastructure\Persistence\Dbal\OrganizationActions;
use Erpify\Shared\Search\Infrastructure\Persistence\Keyset\CursorCodec;
use Erpify\Shared\Search\Infrastructure\Persistence\Keyset\KeysetPaginator;

/**
 * Puts to the planner the statements the timeline's own repository sends: same text, same bound values, same types. A
 * statement restated in a test would keep passing after the repository changed shape.
 *
 * @phpstan-require-extends \Symfony\Bundle\FrameworkBundle\Test\KernelTestCase
 */
trait ExplainsTimelineStatements
{
    private function timelineOver(StatementRecordingConnection $connection): DbalAuditTimelineRepository
    {
        return new DbalAuditTimelineRepository(
            $connection,
            new AuditTimelineKeysetPaginator(
                new AuditTimelineFilterApplier(new OrganizationActions($connection)),
                new KeysetPaginator(new CursorCodec('audit-timeline-plan-test-secret')),
            ),
        );
    }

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

    /** The plan PostgreSQL keeps for a prepared statement, which no value takes part in. */
    private function genericPlanOf(Connection $connection, RecordedStatement $statement): string
    {
        $position = 0;
        $sql = \preg_replace_callback(
            '/(?<!:):([a-z]\w*)/i',
            static function (array $placeholder) use ($statement, &$position): string {
                $value = $statement->params[$placeholder[1]] ?? null;
                $first = $position + 1;
                $position += \is_array($value) ? \count($value) : 1;

                return '$' . \implode(', $', \range($first, $position));
            },
            $statement->sql,
        );
        $connection->executeStatement('SET LOCAL plan_cache_mode = force_generic_plan');
        $connection->executeStatement('PREPARE timeline_page AS ' . $sql);
        $arguments = \implode(', ', \array_fill(0, $position, 'NULL'));
        $plan = $connection->fetchOne(\sprintf('EXPLAIN (FORMAT JSON) EXECUTE timeline_page(%s)', $arguments));
        $connection->executeStatement('DEALLOCATE timeline_page');
        $connection->executeStatement('SET LOCAL plan_cache_mode = auto');
        $this->assertIsString($plan);

        return $plan;
    }
}
