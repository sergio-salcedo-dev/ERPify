<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Gate;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Erpify\Shared\Persistence\Infrastructure\Role\RuntimeRoleInspector;
use Erpify\Shared\Tenancy\Infrastructure\Dbal\RowSecurityOrganization;
use Erpify\Shared\Tenancy\Infrastructure\Registry\TenancyPolicyClauses;
use Erpify\Shared\Tenancy\Infrastructure\Registry\TenancyRegistry;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\Gate\TenantIsolation\SeededOrganization;
use Erpify\Tests\Functional\Gate\TenantIsolation\TenantRows;
use Erpify\Tests\Functional\Gate\TenantIsolation\TwoOrganizations;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\ResolvesRowSecurity;
use Erpify\Tests\Support\Database\OwnerConnection;
use Erpify\Tests\Support\TenancyTableRules;
use Override;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The policy of every table that has one holds the application's own connection, over two organizations with rows
 * of their own and statements that name neither: what a query that forgot its predicate would send.
 *
 * What it cannot see is the sweep connection, a writer on the database's side, and a policy whose expression is
 * wrong in a way these two organizations do not exercise.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the seed, the registry and both connections
 */
#[CoversNothing]
final class RowSecurityEfficacyGateTest extends KernelTestCase
{
    use ResolvesContainerServices;
    use ResolvesRowSecurity;

    /** Where a rewrite is an error and not an answer of no rows. */
    private const array APPEND_ONLY = ['event_store'];

    private Connection $connection;

    private SeededOrganization $mine;

    private SeededOrganization $theirs;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = $this->service(Connection::class);
        $container = self::getContainer();
        [$this->mine, $this->theirs] = (new TwoOrganizations($container, new TenantRows($container)))->seed();
    }

    protected function tearDown(): void
    {
        $this->service(ScopedTenantContext::class)->leave();
        (new TenantRows(self::getContainer()))->empty();
        parent::tearDown();
    }

    /** Asked of the server: a role declared in compose and the role connected are different claims. */
    #[Test]
    public function theApplicationIsConnectedAsARoleThePoliciesHold(): void
    {
        $this->assertSame([], (new RuntimeRoleInspector($this->connection))->problems());
    }

    #[DataProvider('provideATableAnswersWithTheRowsOfTheOrganizationInContextAndNoOtherCases')]
    #[Test]
    public function aTableAnswersWithTheRowsOfTheOrganizationInContextAndNoOther(string $table, string $column): void
    {
        $owner = OwnerConnection::beside($this->connection);
        // A row of nobody is counted too, under the empty string, so one that shows up is a difference.
        $everything = \sprintf(
            'SELECT COALESCE(%1$s::text, \'\'), COUNT(*) FROM %2$s GROUP BY %1$s',
            $column,
            $table,
        );
        $held = $owner->fetchAllKeyValue($everything);
        $this->assertArrayHasKey($this->mine->id, $held, 'the seed gives each organization a row to look for');
        $this->assertArrayHasKey($this->theirs->id, $held);

        $this->assertNobodyIsAnswered($table, $column, $everything);

        foreach ([$this->mine->id, $this->theirs->id] as $organizationId) {
            $this->service(ScopedTenantContext::class)->enter($organizationId);

            $this->assertSame(
                \array_intersect_key($held, [$organizationId => true]),
                $this->connection->fetchAllKeyValue($everything),
            );
        }
    }

    /** The rows of nobody of a log, which every reader above went without. */
    #[Test]
    public function aRowOfNobodyIsWrittenByWhoeverActsForNobodyAndReadByNone(): void
    {
        $id = Uuid::generate();
        $insert = 'INSERT INTO audit_log (id, level, action, actor_type, correlation_id, metadata, occurred_on, '
            . "organization_id) VALUES (?, 'activity', 'NOBODY', 'anonymous', gen_random_uuid(), '{}', now(), NULL)";
        $read = 'SELECT COUNT(*) FROM audit_log WHERE id = ?';

        $this->assertSame(1, $this->connection->executeStatement($insert, [$id]));
        $this->assertSame(1, OwnerConnection::beside($this->connection)->fetchOne($read, [$id]));
        $this->assertSame(0, $this->connection->fetchOne($read, [$id]), 'by whoever wrote it');

        $this->service(ScopedTenantContext::class)->enter($this->mine->id);

        $this->assertSame(0, $this->connection->fetchOne($read, [$id]), 'by an organization');
        $this->assertRefused($insert, Uuid::generate());
    }

    #[DataProvider('provideATableAnswersWithTheRowsOfTheOrganizationInContextAndNoOtherCases')]
    #[Test]
    public function aTableTakesNoWriteForAnOrganizationThatIsNotInContext(string $table, string $column): void
    {
        $theirRow = OwnerConnection::beside($this->connection)->fetchOne(
            \sprintf('SELECT to_jsonb(held) FROM %s held WHERE %s = ? LIMIT 1', $table, $column),
            [$this->theirs->id],
        );
        $insert = \sprintf('INSERT INTO %1$s SELECT * FROM jsonb_populate_record(NULL::%1$s, ?)', $table);
        $give = \sprintf('UPDATE %s SET %s = ?', $table, $column);

        $this->assertRefused($insert, $theirRow);

        $this->service(ScopedTenantContext::class)->enter($this->mine->id);

        $this->assertRefused($insert, $theirRow);
        $this->assertRefused($give, $this->theirs->id);

        foreach (['UPDATE %1$s SET %2$s = %2$s', 'DELETE FROM %1$s'] as $write) {
            $statement = \sprintf($write . ' WHERE %2$s = ?', $table, $column);

            if (\in_array($table, self::APPEND_ONLY, true)) {
                $this->assertRefused($statement, $this->theirs->id);

                continue;
            }

            $this->assertSame(0, $this->connection->executeStatement($statement, [$this->theirs->id]));
        }
    }

    /**
     * @return iterable<string, array{string, string}> the table and the column that holds the organization of a row
     */
    public static function provideATableAnswersWithTheRowsOfTheOrganizationInContextAndNoOtherCases(): iterable
    {
        foreach (TenancyRegistry::read(\dirname(__DIR__, 3) . '/.tenancy-table-policy') as $table => $declaration) {
            if (TenancyTableRules::hasPolicy($declaration)) {
                yield $table => [$table, (string) TenancyTableRules::organizationColumn($declaration)];
            }
        }
    }

    /**
     * The read arm answers for whoever is in context, nobody included, and gives nothing but a look at the rows of
     * that key: no write, no deletion and no lock.
     */
    #[DataProvider('provideAProvenKeyShowsItsRowsAndLetsNobodyTouchThemCases')]
    #[Test]
    public function aProvenKeyShowsItsRowsAndLetsNobodyTouchThem(string $table, string $column): void
    {
        $owner = OwnerConnection::beside($this->connection);
        $theirRow = $owner->fetchAssociative(
            \sprintf(
                'SELECT id, %s AS key, to_jsonb(held) AS copy FROM %s held WHERE organization_id = ?',
                $column,
                $table,
            ),
            [$this->theirs->id],
        );
        [$id, $key, $copy] = [$theirRow['id'] ?? null, $theirRow['key'] ?? null, $theirRow['copy'] ?? null];
        $this->assertIsString($id);
        $this->assertIsString($key);
        $everything = \sprintf('SELECT id FROM %s', $table);
        $keyed = $this->ids($owner, \sprintf('%s WHERE %s = ?', $everything, $column), $key);
        $this->assertContains($id, $keyed);
        $rowSecurity = $this->rowSecurity();

        foreach ([null, $this->mine->id] as $organizationId) {
            $this->service(ScopedTenantContext::class)->enter($organizationId);
            $own = $this->ids($this->connection, $everything);
            $this->assertNotContains($id, $own);

            $read = function () use ($table, $column, $everything, $key, $keyed, $copy, $own): void {
                $shown = $this->ids($this->connection, $everything);
                $this->assertSame($keyed, \array_values(\array_diff($shown, $own)));

                $named = \sprintf(' WHERE %s = ?', $column);
                $this->assertSame([], $this->ids($this->connection, $everything . $named . ' FOR UPDATE', $key));
                $this->assertSame([], $this->ids($this->connection, $everything . $named . ' FOR SHARE', $key));

                foreach (['UPDATE %s SET updated_at = updated_at', 'DELETE FROM %s'] as $write) {
                    $statement = \sprintf($write, $table) . $named;
                    $this->assertSame(0, $this->connection->executeStatement($statement, [$key]));
                }

                $this->assertRefused(
                    \sprintf('INSERT INTO %1$s SELECT * FROM jsonb_populate_record(NULL::%1$s, ?)', $table),
                    $copy,
                );
            };
            $rowSecurity->provenBy($key, $read);
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideAProvenKeyShowsItsRowsAndLetsNobodyTouchThemCases(): iterable
    {
        foreach (TenancyRegistry::read(\dirname(__DIR__, 3) . '/.tenancy-table-policy') as $table => $declaration) {
            foreach (TenancyPolicyClauses::of($declaration)->provenKeyColumns as $column) {
                yield $table . '.' . $column => [$table, $column];
            }
        }
    }

    /**
     * A row of nobody is shown to whoever has proven its key and to no other statement, whoever acts; the key of a row
     * that has an organization shows nothing; and nobody changes or takes one while acting for an organization.
     */
    #[DataProvider('provideARowOfNobodyIsShownByItsKeyAloneCases')]
    #[Test]
    public function aRowOfNobodyIsShownByItsKeyAlone(string $table, string $column): void
    {
        $owner = OwnerConnection::beside($this->connection);
        $of = \sprintf('SELECT %s FROM %s WHERE organization_id IS NOT DISTINCT FROM CAST(? AS UUID)', $column, $table);
        [$nobodys, $theirs] = [$owner->fetchOne($of, [null]), $owner->fetchOne($of, [$this->theirs->id])];
        $this->assertIsString($nobodys, 'the seed plants a row of nobody');
        $this->assertIsString($theirs);
        $copy = $owner->fetchOne(
            \sprintf('SELECT to_jsonb(held) FROM %s held WHERE %s = ?', $table, $column),
            [$nobodys],
        );
        $named = \sprintf('FROM %s WHERE %s = ?', $table, $column);
        $rowSecurity = $this->service(RowSecurityOrganization::class);
        $this->service(ScopedTenantContext::class)->enter($this->mine->id);

        $look = fn (string $key): array => $this->ids(
            $this->connection,
            \sprintf('SELECT %s ', $column) . $named,
            $key,
        );

        $this->assertSame([], $look($nobodys), 'to the organization in context');
        $this->assertSame([$nobodys], $rowSecurity->provenBy($nobodys, static fn (): array => $look($nobodys)));
        $this->assertSame([], $rowSecurity->provenBy($theirs, static fn (): array => $look($theirs)));
        $this->assertSame([], $rowSecurity->provenBy($nobodys, fn (): array => $this->ids(
            $this->connection,
            \sprintf('SELECT %s ', $column) . $named . ' FOR UPDATE',
            $nobodys,
        )));

        $touch = \sprintf('UPDATE %1$s SET %2$s = %2$s WHERE %2$s = ?', $table, $column);

        foreach (['DELETE ' . $named, $touch] as $write) {
            $this->assertSame(0, $rowSecurity->provenBy(
                $nobodys,
                fn (): int|string => $this->connection->executeStatement($write, [$nobodys]),
            ));
        }

        $this->assertRefused(
            \sprintf('INSERT INTO %1$s SELECT * FROM jsonb_populate_record(NULL::%1$s, ?)', $table),
            $copy,
        );
        $this->assertRefused(\sprintf('UPDATE %s SET organization_id = NULL', $table));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideARowOfNobodyIsShownByItsKeyAloneCases(): iterable
    {
        foreach (TenancyRegistry::read(\dirname(__DIR__, 3) . '/.tenancy-table-policy') as $table => $declaration) {
            $column = TenancyPolicyClauses::of($declaration)->nobodysKeyColumn;

            if (null !== $column) {
                yield $table => [$table, $column];
            }
        }
    }

    /**
     * @return list<string> in id order
     */
    private function ids(Connection $connection, string $select, string ...$parameters): array
    {
        $ids = \array_filter($connection->fetchFirstColumn($select, \array_values($parameters)), \is_string(...));
        \sort($ids);

        return $ids;
    }

    private function assertNobodyIsAnswered(string $table, string $column, string $everything): void
    {
        if (!$this->refusesNobody($table)) {
            $this->assertSame([], $this->connection->fetchAllKeyValue($everything), 'with nobody in context');

            return;
        }

        $this->assertRefused($everything);
        $this->assertRefused(\sprintf('UPDATE %1$s SET %2$s = %2$s', $table, $column));
        $this->assertRefused(\sprintf('DELETE FROM %s', $table));
    }

    /** Asked of the server, because it is the policy that says whether nobody is answered with nothing or refused. */
    private function refusesNobody(string $table): bool
    {
        return true === $this->connection->fetchOne(
            "SELECT bool_or(qual LIKE '%required_organization()%') FROM pg_policies WHERE tablename = ?",
            [$table],
        );
    }

    private function assertRefused(string $statement, mixed ...$values): void
    {
        try {
            $this->connection->executeStatement($statement, \array_values($values));
        } catch (DriverException $driverException) {
            $this->assertSame('42501', $driverException->getSQLState(), $driverException->getMessage());

            return;
        }

        $this->fail('The database took it: ' . $statement);
    }
}
