<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Backoffice\Audit;

use Doctrine\DBAL\Connection;
use Erpify\Shared\Search\Domain\Filter;
use Erpify\Shared\Search\Domain\Filters;
use Erpify\Shared\Search\Domain\SearchCriteria;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Asks the planner what the timeline of ONE organization reads when the table holds the rows of several, as the role
 * the application connects as, so each plan carries the policy's own comparison.
 *
 * The page is right whichever index answers, so nothing behavioural notices one going: the cost is of reading and
 * discarding rows, or of reading and sorting them all. Three populations make it visible. A small organization whose
 * few rows are all older than a large one's reaches its first page through the time order alone only after reading the
 * large one's trail. Inside the large one, a rare action is as far. And beside them are many organizations, by whose
 * number a policy can make the planner divide the rows it expects of each. The rows are `ANALYZE`d, because a plan
 * asserted over ambient data is a property of the data, and live in a transaction that is rolled back.
 *
 * @internal
 */
#[CoversNothing]
final class AuditTimelinePlanFunctionalTest extends KernelTestCase
{
    use ExplainsTimelineStatements;
    use SeatsAnOrganization;

    private const int FREQUENT_ROWS = 30000;

    private const int RARE_ROWS = 60;

    /** Several pages of them, so that sorting them all is dearer than reading the first page in order. */
    private const int SMALL_ROWS = 400;

    /** Enough organizations that an estimate divided by them is one row, each with a share of the others' rows. */
    private const int OTHER_ORGANIZATIONS = 200;

    private const int OTHER_ROWS_EACH = 25;

    /** What is rare in the large organization, two of each, and what the others are made of. */
    private const array RARE_HERE = [
        'action' => ['PLAN_RARE_HERE', 'PLAN_RARE_HERE_TOO'],
        'level' => ['security', 'change'],
        'actorType' => ['system', 'anonymous'],
        'resourceType' => ['PlanRareHere', 'PlanRareHereToo'],
    ];

    private const int PAGE_SIZE = 26;

    private Connection $connection;

    private string $large;

    private string $small;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get(Connection::class);
        $this->assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        // A vacuum that ends while the rows go in would have them fill the room earlier runs left, all over the table,
        // and an index over rows out of order is dearer to read.
        OwnerConnection::compact($connection, 'audit_log');
        $this->large = Uuid::generate();
        $this->small = Uuid::generate();

        $connection->beginTransaction();
        $this->enterOrganization($this->large);
        $this->plant('PLAN_FREQUENT', 'user', self::FREQUENT_ROWS, "g * interval '30 seconds'");
        $this->plant('PLAN_RARE', 'system', self::RARE_ROWS, "interval '3 years' + g * interval '1 day'", 'security');
        $this->plantWhatIsRareHere(self::RARE_ROWS, "interval '4 years' + g * interval '1 day'");
        $this->enterOrganization($this->small);
        $this->plant('PLAN_SMALL', 'user', self::SMALL_ROWS, "interval '3 years' + g * interval '1 day'");

        for ($other = 0; $other < self::OTHER_ORGANIZATIONS; ++$other) {
            $this->enterOrganization(Uuid::generate());
            $this->plantWhatIsRareHere(self::OTHER_ROWS_EACH, "g * interval '1 minute'");
        }

        OwnerConnection::letAnalyze($connection, 'audit_log');
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
        parent::tearDown();
    }

    #[DataProvider('provideAPageIsReadInOrderFromAnIndexOfItsOrganizationCases')]
    #[Test]
    public function aPageIsReadInOrderFromAnIndexOfItsOrganization(
        bool $isSmall,
        Filters $filters,
        string $index,
        ?int $matching,
    ): void {
        [$rows] = $this->firstAndLastStatementOfAPage($isSmall ? $this->small : $this->large, $filters, 1);
        $plan = $this->planOf($this->connection, $rows);

        $this->assertStringContainsString(\sprintf('"Index Name": "%s"', $index), $plan);
        $this->assertStringContainsString('"Index Cond": "((organization_id = ', \str_replace(
            '"Index Cond": "(organization_id = ',
            '"Index Cond": "((organization_id = ',
            $plan,
        ));
        $this->assertStringContainsString('"Subplan Name": "InitPlan', $plan, 'the policy asks the settings once');
        $this->assertDoesNotMatchRegularExpression('/"Node Type": "(?:Seq Scan|Sort)"/', $plan);

        if (null !== $matching) {
            $this->assertSame(1, \preg_match('/"Index Name": .+?"Plan Rows": (\d+)/s', $plan, $estimate), $plan);
            $this->assertGreaterThan($matching / 10, (int) $estimate[1], $plan);
            $this->assertLessThan($matching * 10, (int) $estimate[1], $plan);
        }
    }

    /**
     * How many rows match is left out where the planner cannot tell: it does not know that one organization has fewer
     * rows of a level than the others do.
     *
     * @return iterable<string, array{bool, Filters, string, ?int}>
     */
    public static function provideAPageIsReadInOrderFromAnIndexOfItsOrganizationCases(): iterable
    {
        yield 'a small organization beside a large one' => [
            true, new Filters(), 'audit_log_organization_timeline_idx', self::SMALL_ROWS,
        ];
        yield 'a large organization' => [
            false, new Filters(), 'audit_log_organization_timeline_idx', self::FREQUENT_ROWS + 2 * self::RARE_ROWS,
        ];
        yield 'an action that is most of a trail' => [
            false,
            new Filters(Filter::eq('action', 'PLAN_FREQUENT')),
            'audit_log_organization_action_idx',
            self::FREQUENT_ROWS,
        ];
        yield 'a rare action' => [
            false, new Filters(Filter::eq('action', 'PLAN_RARE')), 'audit_log_organization_action_idx', self::RARE_ROWS,
        ];
        yield 'a kind of actor that is rare in this organization alone' => [
            false, new Filters(Filter::eq('actorType', 'system')), 'audit_log_organization_actor_type_idx', null,
        ];
        yield 'a level that is rare in this organization alone' => [
            false, new Filters(Filter::eq('level', 'security')), 'audit_log_organization_level_idx', null,
        ];
        yield 'a type of record that is rare in this organization alone' => [
            false,
            new Filters(Filter::eq('resourceType', 'PlanRareHere')),
            'audit_log_organization_resource_type_idx',
            null,
        ];
    }

    /**
     * The planner expects many rows of each value, because the other organizations have many, so it would find a page
     * of them soon along the timeline. This one's are at the end of it.
     */
    #[DataProvider('provideSeveralValuesAreEachReadFromTheirIndexCases')]
    #[Test]
    public function severalValuesAreEachReadFromTheirIndex(string $column, Filter ...$conditions): void
    {
        $filters = new Filters(...$conditions);
        [$rows] = $this->firstAndLastStatementOfAPage($this->large, $filters, 1);
        $plans = [
            'with the values' => $this->planOf($this->connection, $rows),
            'for any values' => $this->genericPlanOf($this->connection, $rows),
        ];

        foreach ($plans as $which => $plan) {
            $this->assertStringContainsString("\"audit_log_organization_{$column}_idx\"", $plan);
            $this->assertMatchesRegularExpression(
                \sprintf('/"Index Cond": "[^"]*%s\)?(?:::text)? = /', $column),
                $plan,
                $which . ': a value is looked for in the index, not among the rows it returns',
            );
            $this->assertDoesNotMatchRegularExpression('/"Node Type": "(?:Seq Scan|Bitmap Heap Scan)"/', $plan, $which);
        }
    }

    /**
     * @return iterable<string, list<Filter|string>>
     */
    public static function provideSeveralValuesAreEachReadFromTheirIndexCases(): iterable
    {
        $actions = Filter::in('action', self::RARE_HERE['action']);

        yield 'actions' => ['action', $actions];
        yield 'actions within dates' => ['action', $actions, Filter::gte('occurredOn', '2001-01-01T00:00:00+00:00')];
        yield 'levels' => ['level', Filter::in('level', self::RARE_HERE['level'])];
        yield 'kinds of actor' => ['actor_type', Filter::in('actorType', self::RARE_HERE['actorType'])];
        yield 'types of record' => ['resource_type', Filter::in('resourceType', self::RARE_HERE['resourceType'])];
    }

    /** What the others have in plenty, two of each kind, on alternate rows. */
    private function plantWhatIsRareHere(int $rows, string $age): void
    {
        $values = [];

        foreach (self::RARE_HERE as $field => $pair) {
            $values[$field] = \sprintf("CASE WHEN g %% 2 = 0 THEN '%s' ELSE '%s' END", ...$pair);
        }

        $this->connection->executeStatement(
            'INSERT INTO audit_log '
            . '(id, level, action, actor_type, correlation_id, resource_type, metadata, occurred_on) '
            . \sprintf(
                "SELECT gen_random_uuid(), %s, %s, %s, gen_random_uuid(), %s, '{}'::jsonb, now() - (%s) ",
                $values['level'],
                $values['action'],
                $values['actorType'],
                $values['resourceType'],
                $age,
            )
            . \sprintf('FROM generate_series(1, %d) g', $rows),
        );
    }

    /**
     * Neither index is led by the organization, and none is needed: an id names few rows whoever holds them, so what
     * the other organization adds is read and discarded by the handful.
     */
    #[DataProvider('provideTheRowsOfOneIdAreFoundByTheIndexOfThatIdCases')]
    #[Test]
    public function theRowsOfOneIdAreFoundByTheIndexOfThatId(string $field, string $column, string $index): void
    {
        $this->enterOrganization($this->small);
        $id = $this->connection->fetchOne(
            \sprintf('SELECT %s FROM audit_log WHERE organization_id = ? LIMIT 1', $column),
            [$this->small],
        );
        $this->assertIsString($id);

        $filters = new Filters(Filter::eq($field, $id));
        [$rows] = $this->firstAndLastStatementOfAPage($this->small, $filters, 1, expected: 1);
        $plan = $this->planOf($this->connection, $rows);

        $this->assertStringContainsString(\sprintf('"Index Name": "%s"', $index), $plan);
        $this->assertStringNotContainsString('"Seq Scan"', $plan);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideTheRowsOfOneIdAreFoundByTheIndexOfThatIdCases(): iterable
    {
        yield 'an actor' => ['actorId', 'actor_id', 'audit_log_actor_idx'];
        yield 'a correlation' => ['correlationId', 'correlation_id', 'audit_log_correlation_idx'];
    }

    /**
     * A fragment is looked for among the organization's actions, one descent of the index for each, and the rows are
     * read by the names it found.
     */
    #[Test]
    public function aFragmentOfAnActionIsAnsweredWithoutWalkingTheTrail(): void
    {
        $filters = new Filters(Filter::contains('action', 'n_rare_h'));
        [$names, $rows] = $this->firstAndLastStatementOfAPage($this->large, $filters, 2);

        foreach ([$names, $rows] as $statement) {
            $plan = $this->planOf($this->connection, $statement);
            $this->assertStringContainsString('"Index Name": "audit_log_organization_action_idx"', $plan);
            $this->assertStringNotContainsString('"Seq Scan"', $plan);
        }
    }

    #[Test]
    public function aFragmentOfNoActionReadsNoRow(): void
    {
        $filters = new Filters(Filter::contains('action', 'no such action'));
        [, $rows] = $this->firstAndLastStatementOfAPage($this->large, $filters, 2, expected: 0);

        $this->assertStringNotContainsString(
            '"Relation Name"',
            $this->planOf($this->connection, $rows),
            'a typo must not cost the whole trail',
        );
    }

    /**
     * @param positive-int $count how many statements the page is expected to take
     *
     * @return array{RecordedStatement, RecordedStatement} the first and the last of them
     */
    private function firstAndLastStatementOfAPage(
        string $organizationId,
        Filters $filters,
        int $count,
        int $expected = self::PAGE_SIZE,
    ): array {
        $this->enterOrganization($organizationId);
        $recording = StatementRecordingConnection::over($this->connection);
        $page = $this->timelineOver($recording)->search(
            $organizationId,
            new SearchCriteria(limit: self::PAGE_SIZE, filters: $filters),
        );

        $this->assertCount($expected, $page->items);
        $this->assertCount($count, $recording->statements());

        $statements = $recording->statements();
        $first = \array_first($statements);
        $last = \array_last($statements);
        $this->assertInstanceOf(RecordedStatement::class, $first);
        $this->assertInstanceOf(RecordedStatement::class, $last);

        return [$first, $last];
    }

    /** Rows of the organization in context, which is the default of their column. */
    private function plant(
        string $action,
        string $actorType,
        int $rows,
        string $age,
        string $level = 'activity',
    ): void {
        $this->connection->executeStatement(
            'INSERT INTO audit_log (id, level, action, actor_type, actor_id, correlation_id, metadata, occurred_on) '
            . 'SELECT gen_random_uuid(), :level, :action, :actor, '
            . "CASE WHEN CAST(:actor AS TEXT) = 'user' THEN gen_random_uuid() END, gen_random_uuid(), '{}'::jsonb, "
            . 'now() - (' . $age . ') FROM generate_series(1, ' . $rows . ') g',
            ['action' => $action, 'actor' => $actorType, 'level' => $level],
        );
    }
}
