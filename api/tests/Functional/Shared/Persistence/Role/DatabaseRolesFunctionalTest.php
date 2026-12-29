<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Persistence\Role;

use Doctrine\DBAL\Connection;
use Erpify\Shared\Persistence\Infrastructure\Cli\AssertRuntimeRoleCommand;
use Erpify\Shared\Persistence\Infrastructure\Cli\ProvisionDatabaseRolesCommand;
use Erpify\Shared\Persistence\Infrastructure\Role\DatabaseCredential;
use Erpify\Shared\Persistence\Infrastructure\Role\DatabaseRoleProvisioner;
use Erpify\Shared\Persistence\Infrastructure\Role\RuntimeRoleInspector;
use Erpify\Shared\Persistence\Infrastructure\Role\ScramVerifier;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Support\Database\OwnerConnection;
use LogicException;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The roles as the server records them. They belong to the whole server, so the ones planted here have names of
 * their own and are rolled back.
 *
 * @internal
 */
#[CoversClass(DatabaseRoleProvisioner::class)]
#[CoversClass(RuntimeRoleInspector::class)]
#[CoversClass(ProvisionDatabaseRolesCommand::class)]
#[CoversClass(AssertRuntimeRoleCommand::class)]
final class DatabaseRolesFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;

    private const string RUNTIME = 'postgresql://probe_app:first@database/db';

    private const string SWEEP = 'postgresql://probe_sweep:second@database/db';

    private const string ATTRIBUTES = 'SELECT rolcanlogin, rolsuper, rolcreatedb, rolcreaterole, rolreplication, '
        . 'rolbypassrls FROM pg_roles WHERE rolname = ?';

    private const array HELD_BY_POLICIES = [
        'rolcanlogin' => true,
        'rolsuper' => false,
        'rolcreatedb' => false,
        'rolcreaterole' => false,
        'rolreplication' => false,
        'rolbypassrls' => false,
    ];

    private Connection $application;

    private Connection $owner;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->application = $this->service(Connection::class);
        $this->owner = OwnerConnection::openBeside($this->application);
        $this->owner->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->owner->rollBack();
        $this->owner->close();
        parent::tearDown();
    }

    #[Test]
    public function itCreatesTwoRolesThatReadAndWriteRowsAndDifferInOneAttribute(): void
    {
        $this->provision();

        $this->assertSame(self::HELD_BY_POLICIES, $this->owner->fetchAssociative(self::ATTRIBUTES, ['probe_app']));
        $this->assertSame(
            [...self::HELD_BY_POLICIES, 'rolbypassrls' => true],
            $this->owner->fetchAssociative(self::ATTRIBUTES, ['probe_sweep']),
        );
        $this->assertTrue($this->hasPassword('probe_app', 'first'));
        $this->assertTrue($this->hasPassword('probe_sweep', 'second'));
    }

    #[Test]
    public function neitherRoleIsGivenMoreThanItsStatementsNeed(): void
    {
        $this->provision();
        $this->owner->executeStatement('CREATE TABLE probe_added_later (id serial)');

        foreach (['probe_app', 'probe_sweep'] as $role) {
            $data = ['DELETE', 'INSERT', 'SELECT', 'UPDATE'];
            $this->assertSame($data, $this->privileges($role, 'bank'));
            $this->assertSame($data, $this->privileges($role, 'audit_log'));
            $this->assertSame($data, $this->privileges($role, 'document_custody'));
            $this->assertSame(['INSERT', 'SELECT', 'UPDATE'], $this->privileges($role, 'event_store'));
            $this->assertSame(['SELECT'], $this->privileges($role, 'doctrine_migration_versions'));
            $this->assertSame($data, $this->privileges($role, 'probe_added_later'), 'a table a migration adds');
            $this->assertTrue($this->owner->fetchOne(
                "SELECT has_sequence_privilege(?, 'probe_added_later_id_seq', 'USAGE')",
                [$role],
            ));
            $this->assertFalse($this->owner->fetchOne("SELECT has_schema_privilege(?, 'public', 'CREATE')", [$role]));
        }
    }

    #[Test]
    public function aSecondRunRepairsWhatMovedAndLeavesTheRestAsItWas(): void
    {
        $this->provision();
        $stored = "SELECT rolpassword FROM pg_authid WHERE rolname = 'probe_app'";
        $before = $this->owner->fetchOne($stored);

        $this->provision();
        $this->assertSame($before, $this->owner->fetchOne($stored), 'the same password was written again');

        $this->owner->executeStatement('ALTER ROLE probe_app SUPERUSER BYPASSRLS');
        $this->owner->executeStatement('GRANT TRUNCATE ON bank TO probe_app');
        $this->provision('postgresql://probe_app:rotated@database/db');

        $this->assertSame(self::HELD_BY_POLICIES, $this->owner->fetchAssociative(self::ATTRIBUTES, ['probe_app']));
        $this->assertNotContains('TRUNCATE', $this->privileges('probe_app', 'bank'));
        $this->assertTrue($this->hasPassword('probe_app', 'rotated'));
        $this->assertFalse($this->hasPassword('probe_app', 'first'));
    }

    /**
     * Whatever the check refuses to boot on, a run repairs, and so does it what would undo the role without being an
     * attribute of it: a password past its date, and settings stored for the role, `row_security` among them.
     */
    #[Test]
    public function aSecondRunTakesBackMembershipsAnExpiryAndStoredSettings(): void
    {
        $this->provision();
        $database = $this->owner->fetchOne('SELECT quote_ident(current_database())');
        $this->assertIsString($database);

        foreach (
            [
                'GRANT pg_read_all_data TO probe_app',
                // Granted by a role that is not the owner, whom a plain REVOKE does not answer for.
                'CREATE ROLE probe_granter',
                'GRANT pg_monitor TO probe_granter WITH ADMIN OPTION',
                'GRANT pg_monitor TO probe_app GRANTED BY probe_granter',
                "ALTER ROLE probe_app VALID UNTIL '2001-01-01'",
                "ALTER ROLE probe_app SET search_path = 'elsewhere'",
                'ALTER ROLE probe_app IN DATABASE ' . $database . ' SET row_security = off',
            ] as $statement
        ) {
            $this->owner->executeStatement($statement);
        }

        $this->assertSame([2, 1, 2], $this->leftOnTheRole());

        $this->provision();

        $this->assertSame([0, 0, 0], $this->leftOnTheRole());
        $this->owner->executeStatement('SET LOCAL SESSION AUTHORIZATION probe_app');
        $this->assertSame([], (new RuntimeRoleInspector($this->owner))->problems());
    }

    /** The owner as a runtime role would lose its own attributes to the repair above. */
    #[DataProvider('provideTheThreeRolesAreDifferentCases')]
    #[Test]
    public function theThreeRolesAreDifferent(bool $runtimeIsOwner, bool $sweepIsOwner): void
    {
        $owner = $this->owner->fetchOne('SELECT current_user');
        $this->assertIsString($owner);
        $url = \sprintf('postgresql://%s:third@database/db', $owner);

        $this->expectException(LogicException::class);

        $this->provision($runtimeIsOwner ? $url : self::RUNTIME, $sweepIsOwner ? $url : self::RUNTIME);
    }

    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function provideTheThreeRolesAreDifferentCases(): iterable
    {
        yield 'the runtime role is the owner' => [true, false];
        yield 'the sweep role is the owner' => [false, true];
        yield 'one role for both' => [false, false];
    }

    #[Test]
    public function theCommandNamesTheRolesAndNeverTheirPasswords(): void
    {
        $command = new ProvisionDatabaseRolesCommand(
            new DatabaseRoleProvisioner($this->owner),
            self::RUNTIME,
            self::SWEEP,
        );
        $tester = new CommandTester($command);

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertStringContainsString('probe_app', $tester->getDisplay());
        $this->assertStringContainsString('probe_sweep', $tester->getDisplay());
        $this->assertStringNotContainsString('first', $tester->getDisplay());
        $this->assertStringNotContainsString('second', $tester->getDisplay());
    }

    #[Test]
    public function theApplicationsOwnRolePassesTheCheckTheContainerBootsOn(): void
    {
        $tester = new CommandTester(new AssertRuntimeRoleCommand(new RuntimeRoleInspector($this->application)));

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
    }

    #[Test]
    public function theOwnerIsRefusedByTheCheckAndToldWhy(): void
    {
        $tester = new CommandTester(new AssertRuntimeRoleCommand(new RuntimeRoleInspector($this->owner)));

        $this->assertSame(Command::FAILURE, $tester->execute([]));

        foreach (['is a superuser', 'has BYPASSRLS', 'owns tables'] as $problem) {
            $this->assertStringContainsString($problem, $tester->getDisplay());
        }
    }

    /**
     * A member of the owner's role is one `SET ROLE` away from it, whatever its own attributes say.
     */
    #[Test]
    public function aRoleThatCanBecomeAnotherIsRefusedByTheCheck(): void
    {
        $this->provision();
        $this->owner->executeStatement('GRANT pg_read_all_data TO probe_app');
        $this->owner->executeStatement('SET LOCAL SESSION AUTHORIZATION probe_app');

        $this->assertSame(['is a member of another role'], (new RuntimeRoleInspector($this->owner))->problems());
    }

    private function provision(string $runtime = self::RUNTIME, string $sweep = self::SWEEP): void
    {
        (new DatabaseRoleProvisioner($this->owner))->provision(
            DatabaseCredential::fromUrl('RUNTIME', $runtime),
            DatabaseCredential::fromUrl('SWEEP', $sweep),
        );
    }

    /**
     * @return list<mixed> memberships, a date the password ends on, and stored settings of `probe_app`
     */
    private function leftOnTheRole(): array
    {
        return \array_values($this->owner->fetchAssociative(
            'SELECT (SELECT COUNT(*) FROM pg_auth_members WHERE member = r.oid) AS a, '
            . '(SELECT COUNT(*) FROM pg_roles d WHERE d.oid = r.oid AND isfinite(d.rolvaliduntil)) AS b, '
            . '(SELECT COUNT(*) FROM pg_db_role_setting WHERE setrole = r.oid) AS c '
            . "FROM pg_roles r WHERE r.rolname = 'probe_app'",
        ) ?: []);
    }

    private function hasPassword(string $role, string $password): bool
    {
        $verifier = $this->owner->fetchOne('SELECT rolpassword FROM pg_authid WHERE rolname = ?', [$role]);

        return \is_string($verifier) && ScramVerifier::matches($verifier, $password);
    }

    /**
     * @return list<mixed>
     */
    private function privileges(string $role, string $table): array
    {
        return $this->owner->fetchFirstColumn(
            "SELECT p FROM unnest(ARRAY['DELETE', 'INSERT', 'MAINTAIN', 'REFERENCES', 'SELECT', 'TRIGGER', "
            . "'TRUNCATE', 'UPDATE']) p WHERE has_table_privilege(?, ?, p) ORDER BY p",
            [$role, $table],
        );
    }
}
