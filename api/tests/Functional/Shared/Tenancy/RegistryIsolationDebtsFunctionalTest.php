<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Tenancy;

use Doctrine\DBAL\Connection;
use Erpify\Shared\Persistence\Infrastructure\Migration\MigrationsNotShipped;
use Erpify\Shared\Persistence\Infrastructure\Migration\PendingMigrations;
use Erpify\Shared\Tenancy\Application\IsolationDebts;
use Erpify\Shared\Tenancy\Infrastructure\Registry\RegistryIsolationDebts;
use Erpify\Shared\Tenancy\Infrastructure\Registry\TenancyDeclaration;
use Erpify\Shared\Tenancy\Infrastructure\Registry\TenancyRegistry;
use Erpify\Shared\Tenancy\Infrastructure\Registry\UnusableTenancyRegistry;
use Erpify\Shared\Tenancy\Infrastructure\RowSecurity\RowSecurityPolicies;
use Erpify\Shared\Tenancy\Infrastructure\RowSecurity\TablePolicies;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Support\Database\OwnerConnection;
use Erpify\Tests\Support\TenancyRegistryCopy;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * What keeps an installation from holding a second organization, asked of copies of the registries and of the real
 * schema. Every case starts from what ships, so the one line it breaks is the one it reads back.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") one test for each thing that is owed
 */
#[CoversClass(MigrationsNotShipped::class)]
#[CoversClass(TablePolicies::class)]
#[CoversClass(RowSecurityPolicies::class)]
#[CoversClass(RegistryIsolationDebts::class)]
#[CoversClass(PendingMigrations::class)]
#[CoversClass(TenancyRegistry::class)]
#[CoversClass(UnusableTenancyRegistry::class)]
#[CoversClass(TenancyDeclaration::class)]
final class RegistryIsolationDebtsFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;

    private Connection $connection;

    private TenancyRegistryCopy $registries;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = $this->service(Connection::class);
        $this->registries = TenancyRegistryCopy::committed();
    }

    protected function tearDown(): void
    {
        $this->registries->discard();
        parent::tearDown();
    }

    #[Test]
    public function theRegistriesThatShipOverASchemaThatHoldsThemOweNothing(): void
    {
        $this->assertSame([], $this->debts());
    }

    /**
     * The container's own reader is given the files that ship, so what is proven over copies is proven of them.
     */
    #[Test]
    public function theContainerReadsTheRegistriesThatShipWithTheCode(): void
    {
        $this->assertSame($this->debts(), $this->service(IsolationDebts::class)->outstanding());
    }

    /**
     * @param non-empty-string $pattern
     */
    #[Test]
    #[DataProvider('provideALineOutsideTheGrammarIsADebtCases')]
    public function aLineOutsideTheGrammarIsADebt(
        string $file,
        string $pattern,
        string $replacement,
        string $debt,
    ): void {
        $this->assertSame(1, $this->registries->rewrite($file, $pattern, $replacement));

        $this->assertSame([$debt], $this->debts());
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function provideALineOutsideTheGrammarIsADebtCases(): iterable
    {
        $tables = TenancyRegistryCopy::TABLES;
        $entryPoints = TenancyRegistryCopy::ENTRY_POINTS;
        $routes = TenancyRegistryCopy::ROUTES;

        $putsItOff = static fn (string $word): string => \sprintf(': `%s` puts an isolation off. ', $word)
            . 'Whatever is added is isolated in the same change: a table, a route, an entry point, a limiter, a cache '
            . 'or a static (docs/rules/database.md, "Scoping a context by organization"): ';

        yield 'a table to isolate later' => [
            $tables,
            '/^bank  .*$/m',
            'bank => tenant-owned :: unscoped until mt-99',
            $tables . $putsItOff('unscoped') . 'bank => tenant-owned :: unscoped until mt-99',
        ];
        yield 'a table without its policy' => [
            $tables,
            '/^bank  .*$/m',
            'bank => tenant-owned :: no policy until mt-99: a reason',
            $tables . $putsItOff('no policy') . 'bank => tenant-owned :: no policy until mt-99: a reason',
        ];
        yield 'an entry point to isolate later' => [
            $entryPoints,
            '/^organization:administrator:create .*$/m',
            'organization:administrator:create => tenant-bound :: unscoped until mt-99',
            $entryPoints . $putsItOff('unscoped')
                . 'organization:administrator:create => tenant-bound :: unscoped until mt-99',
        ];
        yield 'a clause of a route to settle later' => [
            $routes,
            '/^backoffice_bank_get .*$/m',
            'backoffice_bank_get => tenant-scoped :: path id=bank until mt-99',
            $routes . $putsItOff('until') . 'backoffice_bank_get => tenant-scoped :: path id=bank until mt-99',
        ];
        yield "a table with the column, called a person's" => [
            $tables,
            '/^bank  .*$/m',
            'bank => identity',
            'Nothing holds the organization_id of bank, and .tenancy-table-policy does not say why.',
        ];
        yield 'a verdict nobody knows' => [
            $routes,
            '/^(backoffice_invitation_create\s+=> )tenant-scoped/m',
            '$1tenant-scooped',
            $routes . ': backoffice_invitation_create has the unknown verdict "tenant-scooped".',
        ];
        yield 'a line that is not one' => [
            $entryPoints,
            '/^organization:administrator:create .*$/m',
            'organization:administrator:create',
            $entryPoints . ': Malformed line (expected `<key> => <verdict> [:: <clause>]`): '
                . 'organization:administrator:create',
        ];
        yield 'a line that is there twice' => [
            $entryPoints,
            '/^organization:administrator:create .*$/m',
            "$0\n$0",
            $entryPoints . ': Duplicate line for "organization:administrator:create".',
        ];
    }

    /**
     * A copy cut short after a whole line parses, and what it lost is what would have been owed.
     */
    #[Test]
    #[DataProvider('provideARegistryThatIsNotWholeIsADebtCases')]
    public function aRegistryThatIsNotWholeIsADebt(string $file): void
    {
        $this->registries->rewrite($file, '/[^\n]+\n\s*# end\n$/', '');
        $this->assertSame([$file . ': The registry does not end with `# end`.'], $this->debts());

        $this->registries->rewrite($file, '/^(?!# end).*\n/m', '');
        $this->registries->rewrite($file, '/\z/', "# end\n");
        $this->assertSame([$file . ': The registry classifies nothing.'], $this->debts());

        $this->registries->delete($file);
        $this->assertSame([$file . ': The registry cannot be read.'], $this->debts());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideARegistryThatIsNotWholeIsADebtCases(): iterable
    {
        yield 'the tables' => [TenancyRegistryCopy::TABLES];
        yield 'the entry points' => [TenancyRegistryCopy::ENTRY_POINTS];
        yield 'the routes' => [TenancyRegistryCopy::ROUTES];
    }

    #[Test]
    public function aTableOfTheDatabaseWithNoLineIsADebtAndSoIsALineWithNoTable(): void
    {
        $this->assertSame(1, $this->registries->rewrite(TenancyRegistryCopy::TABLES, '/^bank  /m', 'bnak  '));

        $this->assertSame([
            'The database has the table bank, which .tenancy-table-policy does not classify.',
            '.tenancy-table-policy classifies bnak, a table the database does not have.',
        ], $this->debts());
    }

    /**
     * The registry says the table is an organization's and the gates held it to a policy; the database behind this
     * code is another one, or somebody changed it.
     */
    #[Test]
    #[DataProvider('provideATableOfAnOrganizationWithNoPolicyInForceIsADebtCases')]
    public function aTableOfAnOrganizationWithNoPolicyInForceIsADebt(string $table, string $change): void
    {
        $owner = OwnerConnection::beside($this->connection);
        $owner->beginTransaction();

        try {
            $owner->executeStatement($change);

            $this->assertSame(
                [\sprintf('No policy in force holds the rows of %s in the database.', $table)],
                $this->registries->debts($owner, $this->connection)->outstanding(),
            );
        } finally {
            $owner->rollBack();
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideATableOfAnOrganizationWithNoPolicyInForceIsADebtCases(): iterable
    {
        yield 'row security off' => ['bank', 'ALTER TABLE bank DISABLE ROW LEVEL SECURITY'];
        yield 'not forced on the owner' => ['bank', 'ALTER TABLE bank NO FORCE ROW LEVEL SECURITY'];
        yield 'a log that names an organization' => ['audit_log', 'ALTER TABLE audit_log DISABLE ROW LEVEL SECURITY'];
        yield 'the event log' => ['event_store', 'ALTER TABLE event_store DISABLE ROW LEVEL SECURITY'];
        yield 'one that shows everything' => ['bank', 'ALTER POLICY bank_organization ON bank USING (true)'];
        yield 'one that takes any write' => ['bank', 'ALTER POLICY bank_organization ON bank WITH CHECK (true)'];
        yield 'one that names another column' => [
            'bank', 'ALTER POLICY bank_organization ON bank USING (id = (SELECT current_organization()))',
        ];
        yield 'one for reads alone' => ['bank', <<<'SQL'
            DO $$ BEGIN
                DROP POLICY bank_organization ON bank;
                CREATE POLICY bank_organization ON bank FOR SELECT
                    USING (organization_id = (SELECT current_organization()));
            END $$
            SQL];
        yield 'another beside it that shows everything' => [
            'bank', 'CREATE POLICY bank_wide ON bank FOR SELECT USING (true)',
        ];
        yield 'a trail that shows everything' => [
            'audit_log', 'ALTER POLICY audit_log_organization ON audit_log USING (true)',
        ];
        yield 'an event log that shows everything' => [
            'event_store', 'ALTER POLICY event_store_read ON event_store USING (true)',
        ];
        yield 'an image that shows everything' => ['image', 'ALTER POLICY image_organization ON image USING (true)'];
        yield 'one that a key the line does not name gets past' => [
            'bank', 'CREATE POLICY arm ON bank FOR SELECT '
                . 'USING (NULLIF(id = (SELECT proven_key()), false) IS NOT NULL)',
        ];
        yield 'one without the key its line names' => [
            'membership', 'DROP POLICY membership_proven_key ON membership',
        ];
        yield 'one with rows of nobody that its line does not name' => ['bank', <<<'SQL'
            DROP POLICY bank_organization ON bank;
            CREATE POLICY bank_organization ON bank USING (organization_id = (SELECT required_organization()))
                WITH CHECK (organization_id IS NOT DISTINCT FROM (SELECT current_organization()));
            CREATE POLICY arm ON bank FOR SELECT
                USING (NULLIF(organization_id IS NULL AND id = (SELECT proven_key()), false) IS NOT NULL)
            SQL];
        yield 'no policy at all' => ['bank', <<<'SQL'
            DO $$ DECLARE held name; BEGIN
                FOR held IN SELECT polname FROM pg_policy WHERE polrelid = CAST('bank' AS regclass) LOOP
                    EXECUTE format('DROP POLICY %I ON bank', held);
                END LOOP;
            END $$
            SQL];
    }

    /**
     * Whoever creates a second organization relies on it: without the trigger an older release runs over both.
     */
    #[Test]
    #[DataProvider('provideAnOlderReleaseThatWouldNotBeRefusedIsADebtCases')]
    public function anOlderReleaseThatWouldNotBeRefusedIsADebt(string $change): void
    {
        $owner = OwnerConnection::beside($this->connection);
        $owner->beginTransaction();

        try {
            $owner->executeStatement($change);

            $this->assertSame(
                ['The database does not refuse an older release: projection_checkpoint has lost its trigger.'],
                $this->registries->debts($owner, $this->connection)->outstanding(),
            );
        } finally {
            $owner->rollBack();
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAnOlderReleaseThatWouldNotBeRefusedIsADebtCases(): iterable
    {
        yield 'the trigger is gone' => [
            'DROP TRIGGER projection_checkpoint_of_this_release ON projection_checkpoint',
        ];
        yield 'the trigger is off' => [
            'ALTER TABLE projection_checkpoint DISABLE TRIGGER projection_checkpoint_of_this_release',
        ];
    }

    #[Test]
    public function aMigrationTheDatabaseHasNotRunIsADebt(): void
    {
        $owner = OwnerConnection::beside($this->connection);
        $owner->beginTransaction();

        try {
            $owner->executeStatement(
                "DELETE FROM doctrine_migration_versions WHERE version LIKE '%Version20261230090000'",
            );

            $this->assertSame(
                ['The database has not run the migration Version20261230090000.'],
                $this->registries->debts($owner, $this->connection)->outstanding(),
            );
        } finally {
            $owner->rollBack();
        }
    }

    /** An image that lost them would have every migration run, whatever the database. */
    #[Test]
    #[DataProvider('provideAnImageWithoutItsMigrationsIsADebtCases')]
    public function anImageWithoutItsMigrationsIsADebt(string $directory): void
    {
        $this->assertSame(
            ['This image does not hold its migrations, so nobody can say which of them the database lacks.'],
            $this->registries->debts($this->connection, migrations: $directory)->outstanding(),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAnImageWithoutItsMigrationsIsADebtCases(): iterable
    {
        yield 'a directory with none' => [__DIR__];
        yield 'no directory' => [__DIR__ . '/nothing'];
    }

    #[Test]
    public function aConnectionNoPolicyAppliesToIsADebt(): void
    {
        $debts = $this->registries
            ->debts($this->connection, OwnerConnection::beside($this->connection))
            ->outstanding()
        ;

        $this->assertContains('No policy applies to a role that owns tables.', $debts);
    }

    /**
     * @return list<string>
     */
    private function debts(): array
    {
        return $this->registries->debts($this->connection)->outstanding();
    }
}
