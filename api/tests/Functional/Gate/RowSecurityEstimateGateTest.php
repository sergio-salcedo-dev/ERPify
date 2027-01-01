<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Gate;

use Doctrine\DBAL\Connection;
use Erpify\Shared\Event\Domain\DomainEventMapper;
use Erpify\Shared\Event\Infrastructure\Mapper\ReflectionDomainEventMapper;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Support\Database\OwnerConnection;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The policy of a table does not mislead the planner about how many rows an organization has there.
 *
 * A statement names its organization and the policy names it again. PostgreSQL folds two equalities with one column
 * into one, but not an equality and an `OR`: it takes those for independent conditions and multiplies them, so the
 * estimate is divided by the number of organizations. A page read in order then looks dearer than reading and sorting
 * everything the organization has, and that is what is done.
 *
 * Each table is stood in for by one with its columns and the text of its own policies, so no constraint has to be met
 * to fill it. It has no index: what is judged is the estimate, and the plans of the real statements have their tests.
 *
 * @internal
 */
#[CoversNothing]
final class RowSecurityEstimateGateTest extends KernelTestCase
{
    use ResolvesContainerServices;

    private const int ORGANIZATIONS = 200;

    private const int ROWS_EACH = 100;

    #[DataProviderExternal(
        RowSecurityEfficacyGateTest::class,
        'provideATableAnswersWithTheRowsOfTheOrganizationInContextAndNoOtherCases',
    )]
    #[Test]
    public function theRowsOfAnOrganizationAreEstimatedWithinAnOrderOfMagnitude(string $table, string $column): void
    {
        $estimate = $this->estimateOver($table, $column);

        $this->assertGreaterThan(self::ROWS_EACH / 10, $estimate);
        $this->assertLessThan(self::ROWS_EACH * 10, $estimate);
    }

    /** The same condition with nothing around it, which is what the planner is misled by. */
    #[DataProvider('provideAConditionWrittenBareIsSeenCases')]
    #[Test]
    public function aConditionWrittenBareIsSeen(string $table): void
    {
        $bare = static fn (string $condition): string => (string) \preg_replace(
            '/NULLIF\((.+), false\) IS NOT NULL/s',
            '$1',
            $condition,
        );

        $this->assertLessThan(self::ROWS_EACH / 10, $this->estimateOver($table, 'organization_id', $bare));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAConditionWrittenBareIsSeenCases(): iterable
    {
        yield 'after an OR' => ['audit_log'];
        yield 'in a policy of its own' => ['membership'];
    }

    /**
     * @param (callable(string): string)|null $rewrite what to make of the condition of each policy
     */
    private function estimateOver(string $table, string $column, ?callable $rewrite = null): int
    {
        self::bootKernel();
        $application = $this->service(Connection::class);
        $role = $application->fetchOne('SELECT quote_ident(current_user)');
        $this->assertIsString($role);
        $owner = OwnerConnection::openBeside($application);
        $owner->beginTransaction();

        try {
            $organizationId = $this->standInFor($owner, $table, $column, $role, $rewrite);
            $owner->executeStatement('SET LOCAL ROLE ' . $role);
            $owner->executeStatement("SELECT set_config('app.organization_id', ?, true)", [$organizationId]);
            $this->assertSame(self::ROWS_EACH, $owner->fetchOne('SELECT COUNT(*) FROM stand_in'), 'the policy holds');

            $plan = $owner->fetchOne(
                \sprintf('EXPLAIN (FORMAT JSON) SELECT * FROM stand_in WHERE %s = ', $column)
                . $owner->quote($organizationId),
            );
            $this->assertIsString($plan);
            $this->assertSame(1, \preg_match('/"Plan Rows": (\d+)/', $plan, $estimate));

            return (int) $estimate[1];
        } finally {
            $owner->rollBack();
            $owner->close();
        }
    }

    /** The policy of the log of events shows some of them by name, so the fewer names there are the more it expects. */
    private function namesOfEvents(): int
    {
        $classes = (new ReflectionProperty(ReflectionDomainEventMapper::class, 'classByKey'))
            ->getValue($this->service(DomainEventMapper::class))
        ;
        $this->assertIsArray($classes);

        return \count($classes);
    }

    /**
     * @param (callable(string): string)|null $rewrite
     *
     * @return string one of the organizations it was filled for
     */
    private function standInFor(
        Connection $owner,
        string $table,
        string $column,
        string $role,
        ?callable $rewrite,
    ): string {
        $owner->executeStatement(\sprintf('CREATE TABLE stand_in (LIKE %s)', $table));
        /** @var array<string, string> $columns */
        $columns = $owner->fetchAllKeyValue(
            'SELECT quote_ident(attname), format_type(atttypid, NULL) FROM pg_attribute '
            . "WHERE attrelid = 'stand_in'::regclass AND attnum > 0",
        );
        $values = [];
        $names = $this->namesOfEvents();

        foreach ($columns as $name => $type) {
            $owner->executeStatement(\sprintf('ALTER TABLE stand_in ALTER %s DROP NOT NULL', $name));
            $values[$name] = match (true) {
                $name === $column => 'o.id',
                'uuid' === $type => 'gen_random_uuid()',
                'jsonb' === $type => "'{}'",
                \in_array($type, ['character varying', 'text'], true) => "'v' || g % " . $names,
                default => 'NULL',
            };
        }

        $owner->executeStatement(
            'CREATE TEMPORARY TABLE organizations ON COMMIT DROP AS '
            . 'SELECT gen_random_uuid() AS id FROM generate_series(1, ' . self::ORGANIZATIONS . ')',
        );
        $owner->executeStatement(\sprintf(
            'INSERT INTO stand_in (%s) SELECT %s FROM organizations o, generate_series(1, %d) g',
            \implode(', ', \array_keys($values)),
            \implode(', ', $values),
            self::ROWS_EACH,
        ));
        $this->holdAsTheTableIs($owner, $table, $rewrite);
        $owner->executeStatement('GRANT SELECT ON stand_in TO ' . $role);
        $owner->executeStatement('ANALYZE stand_in');
        $organizationId = $owner->fetchOne('SELECT id FROM organizations LIMIT 1');
        $this->assertIsString($organizationId);

        return $organizationId;
    }

    /**
     * Gives it the policies the table is read under, with their own text unless it is to be rewritten.
     *
     * @param (callable(string): string)|null $rewrite
     */
    private function holdAsTheTableIs(Connection $owner, string $table, ?callable $rewrite): void
    {
        $policies = $owner->fetchFirstColumn(
            "SELECT qual FROM pg_policies WHERE tablename = ? AND cmd IN ('ALL', 'SELECT')",
            [$table],
        );
        $this->assertNotSame([], $policies);
        $owner->executeStatement('ALTER TABLE stand_in ENABLE ROW LEVEL SECURITY');

        foreach ($policies as $number => $condition) {
            $this->assertIsString($condition);

            if (null !== $rewrite) {
                $condition = $rewrite($condition);
            }

            $owner->executeStatement(
                \sprintf('CREATE POLICY held_%d ON stand_in FOR SELECT USING (%s)', $number, $condition),
            );
        }
    }
}
