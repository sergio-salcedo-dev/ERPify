<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Gate;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261229075429;
use DoctrineMigrations\Version20261229110000;
use DoctrineMigrations\Version20261229170000;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Support\Database\OwnerConnection;
use Erpify\Tests\Support\RepositoryRoot;
use Override;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Process\Process;

/**
 * Runs the very command `restore-prod.sh` runs in the database container, over two throwaway databases of the test
 * server: a dump taken under the schema of two migrations ago is loaded over the current one. And the statement that
 * asks each of them who may enter, which the script runs before and after that.
 *
 * The clients of PostgreSQL are in that container and not in this one, so the server runs them: `COPY … PROGRAM`, as
 * the owner, which is a superuser here.
 *
 * **What a green does not prove.** The script around the command is driven with a fake Compose
 * (RestoreProdRecoveryModeGateTest), and a command cut by a signal is not run here.
 *
 * @internal
 */
#[CoversNothing]
final class RestoreOverNewerSchemaGateTest extends KernelTestCase
{
    /** A key and a policy on tables of the dump, a function, and a view that reads a table of the dump. */
    private const string NEWER = 'SELECT '
        . "(SELECT COUNT(*) FROM pg_constraint WHERE conname = 'fk_event_store_organization')"
        . " + (SELECT COUNT(*) FROM pg_policy WHERE polname = 'event_store_read')"
        . " + (SELECT COUNT(*) FROM pg_proc WHERE proname = 'events_being_projected')"
        . " + (SELECT COUNT(*) FROM pg_views WHERE viewname = 'organization_people')";

    private Connection $server;

    private Connection $live;

    private string $liveName;

    private string $olderName;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        require_once \dirname(__DIR__, 3) . '/migrations/2026/Version20261229075429.php';
        require_once \dirname(__DIR__, 3) . '/migrations/2026/Version20261229110000.php';
        require_once \dirname(__DIR__, 3) . '/migrations/2026/Version20261229170000.php';
        $application = self::getContainer()->get(Connection::class);
        $this->assertInstanceOf(Connection::class, $application);

        $test = $application->getDatabase();
        $this->assertIsString($test);
        $this->server = OwnerConnection::openBeside($application);
        $this->liveName = $test . '_restore_live';
        $this->olderName = $test . '_restore_older';

        foreach ([$this->liveName, $this->olderName] as $database) {
            $this->server->executeStatement(\sprintf('DROP DATABASE IF EXISTS "%s" WITH (FORCE)', $database));
            $this->server->executeStatement(\sprintf('CREATE DATABASE "%s"', $database));
            $this->assertSame(0, $this->inTheDatabaseContainer(\sprintf(
                "set -o pipefail\n"
                . 'pg_dump -U "$POSTGRES_USER" --schema-only "%s" | psql -X -q -o /dev/null -U "$POSTGRES_USER" "%s"',
                $test,
                $database,
            )));
        }

        $this->live = OwnerConnection::openBeside($application, $this->liveName);
        $older = OwnerConnection::openBeside($application, $this->olderName);
        self::migrate($older, 'down');
        self::nameAnOrganization($older, 'Of the dump');
        $older->close();
        self::nameAnOrganization($this->live, 'Of today');
        $this->assertSame(4, $this->live->fetchOne(self::NEWER), 'the premise: the live schema is newer than the dump');
    }

    protected function tearDown(): void
    {
        $this->live->close();

        foreach ([$this->liveName, $this->olderName] as $database) {
            $this->server->executeStatement(\sprintf('DROP DATABASE IF EXISTS "%s" WITH (FORCE)', $database));
        }
        $this->server->close();
        parent::tearDown();
    }

    #[Test]
    public function aDumpOlderThanTheSchemaReplacesItAndIsMigrated(): void
    {
        $this->assertSame(0, $this->restore('cat'));

        $this->assertSame(['Of the dump'], $this->organizations());
        $this->assertSame(0, $this->live->fetchOne(self::NEWER), 'nothing of the newer schema stays behind');
        $this->assertTrue($this->live->fetchOne(
            "SELECT nspowner = 'pg_database_owner'::regrole FROM pg_namespace WHERE nspname = 'public'",
        ));

        self::migrate($this->live, 'up');
        $this->assertSame(4, $this->live->fetchOne(self::NEWER));
    }

    #[Test]
    public function aDumpCutShortLeavesTheDatabaseAsItWas(): void
    {
        $this->assertSame(75, $this->restore('head -c 60000'));

        $this->assertSame(['Of today'], $this->organizations());
        $this->assertSame(4, $this->live->fetchOne(self::NEWER));
    }

    /**
     * What the live database said of itself is compared with the older dump once that one is migrated, so both are read
     * in the same shape: the older one kept the roles in the account and the address of an invitation in another table.
     */
    #[Test]
    public function whoAnOlderDumpLetsBackInIsSaid(): void
    {
        [$organization, $person, $invited, $invitation] = \array_map(
            Uuid::generate(...),
            \range(1, 4),
        );
        self::nameAnOrganization($this->live, "Of\nboth", $organization);
        self::plantAnAccount($this->live, $invited, 'INVITED');
        self::plantAnInvitation($this->live, $invitation, $organization, $invited, 'REVOKED');
        $older = OwnerConnection::openBeside($this->live, $this->olderName);
        self::nameAnOrganization($older, 'Of both', $organization);
        self::plantAnAccount($older, $person, 'ACTIVE', ['roles' => '["VIEWER","ADMIN"]']);
        self::plantAnAccount($older, $invited, 'INVITED', ['roles' => '["VIEWER"]']);
        self::plantAMembership($older, $person, $organization);
        self::plantAMembership($older, $invited, $organization);
        self::plantAnInvitation($older, $invitation, $organization, $invited, 'SENT', [
            'provisions_identity' => 'true',
        ]);
        $older->close();

        $before = $this->whoMayEnter($this->liveName);
        $this->assertStringContainsString("organization\t" . $organization . "\tOf both\n", $before);
        $this->assertSame(0, $this->restore('cat'));
        self::migrate($this->live, 'up');
        $after = $this->whoMayEnter($this->liveName);

        $this->assertStringContainsString(
            \implode("\t", ['membership', $person, $organization, 'ACTIVE', 'ADMIN,VIEWER']),
            $after,
        );
        $said = $this->undone($before, $after);
        $of = ' --organization=' . $organization;
        $this->assertStringContainsString('identity:membership:demote ' . $person . $of, $said);
        $this->assertStringContainsString('identity:gdpr:erase-subject ' . $person, $said);
        $this->assertStringContainsString('iam:invitation:revoke ' . $invitation . $of, $said);
        $this->assertStringContainsString('  Of today', $said);
        $this->assertStringNotContainsString('erase-subject ' . $invited, $said);
        $this->assertSame('', $this->undone($after, $after));
    }

    #[Test]
    public function aDatabaseWithNothingInItLetsNobodyIn(): void
    {
        $this->assertSame("end\n", $this->whoMayEnter('postgres'));
    }

    /** One of a shape the statement does not know is refused, so that it is never taken for a shorter list. */
    #[Test]
    public function aDatabaseOfAnotherShapeIsAnError(): void
    {
        $this->live->executeStatement('ALTER TABLE membership DROP COLUMN status CASCADE');

        $this->assertSame(3, $this->askWhoMayEnter($this->liveName));
    }

    private function whoMayEnter(string $database): string
    {
        $this->assertSame(0, $this->askWhoMayEnter($database));

        $said = $this->server->fetchOne('SELECT string_agg(line, chr(10) ORDER BY number) FROM said');
        $this->assertIsString($said);

        return $said . "\n";
    }

    private function askWhoMayEnter(string $database): int
    {
        $file = '/tmp/' . $database . '.who-may-enter';
        $status = $this->inTheDatabaseContainer(\sprintf(
            'printf %%s %s | psql -X -q -At -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "%s" -f - > %s',
            \escapeshellarg(self::ofTheScripts('access.sh', 'printf %s "$ACCESS_STATE"')),
            $database,
            $file,
        ));
        $this->server->executeStatement('DROP TABLE IF EXISTS said');
        $this->server->executeStatement('CREATE TEMP TABLE said (number serial, line text)');
        $this->server->executeStatement(\sprintf(
            "COPY said (line) FROM PROGRAM 'cat %1\$s; rm %1\$s' (FORMAT csv, DELIMITER E'\\x01', QUOTE E'\\x02')",
            $file,
        ));

        return $status;
    }

    private function undone(string $before, string $after): string
    {
        return self::ofTheScripts(
            'access.sh',
            'access_undone <(printf %s "$2") <(printf %s "$3")',
            $before,
            $after,
        );
    }

    /**
     * Runs something of a library of the scripts, in this container.
     */
    private static function ofTheScripts(string $library, string $command, string ...$arguments): string
    {
        $script = new Process([
            'bash',
            '-c',
            '. "$1/scripts/deploy/lib/' . $library . '"; ' . $command,
            'bash',
            (string) RepositoryRoot::path(),
            ...$arguments,
        ]);
        $script->mustRun();

        return $script->getOutput();
    }

    /**
     * @param string $through what the dump passes through on its way to the restore
     */
    private function restore(string $through): int
    {
        return $this->inTheDatabaseContainer(\sprintf(
            'pg_dump -U "$POSTGRES_USER" -Fc "%s" | %s | POSTGRES_DB="%s" sh -c %s',
            $this->olderName,
            $through,
            $this->liveName,
            \escapeshellarg(self::ofTheScripts('database.sh', 'printf %s "$DATABASE_RESTORE"')),
        ));
    }

    /**
     * @return int how the last command of the pipeline ended
     */
    private function inTheDatabaseContainer(string $command): int
    {
        $owner = $this->server->fetchOne('SELECT current_user');
        $this->assertIsString($owner);
        $this->server->executeStatement('CREATE TEMP TABLE IF NOT EXISTS ended (status int)');
        $this->server->executeStatement('TRUNCATE ended');
        $this->server->executeStatement(\sprintf(
            'COPY ended FROM PROGRAM %s',
            $this->server->quote(\sprintf(
                "export POSTGRES_USER=%s\n{ %s\n} >&2; echo $?",
                \escapeshellarg($owner),
                $command,
            )),
        ));
        $status = $this->server->fetchOne('SELECT status FROM ended');
        $this->assertIsInt($status);

        return $status;
    }

    /**
     * @return list<mixed>
     */
    private function organizations(): array
    {
        return $this->live->fetchFirstColumn('SELECT name FROM organization');
    }

    private static function nameAnOrganization(Connection $connection, string $name, ?string $id = null): void
    {
        self::plant($connection, 'organization', ['id' => $id ?? Uuid::generate(), 'name' => $name]);
    }

    /**
     * @param array<string, string> $ofTheOlderSchema
     */
    private static function plantAnAccount(
        Connection $connection,
        string $id,
        string $status,
        array $ofTheOlderSchema = [],
    ): void {
        self::plant($connection, 'identity_user', [
            'id' => $id,
            'email' => $id . '@example.com',
            'status' => $status,
            'failed_attempts' => 0,
            ...$ofTheOlderSchema,
        ]);
    }

    private static function plantAMembership(Connection $connection, string $person, string $organization): void
    {
        self::plant($connection, 'membership', [
            'id' => Uuid::generate(),
            'user_id' => $person,
            'organization_id' => $organization,
        ]);
    }

    /**
     * @param array<string, string> $ofTheOlderSchema
     */
    private static function plantAnInvitation(
        Connection $connection,
        string $id,
        string $organization,
        string $invited,
        string $status,
        array $ofTheOlderSchema = [],
    ): void {
        self::plant($connection, 'iam_invitation', [
            'id' => $id,
            'organization_id' => $organization,
            'invited_user_id' => $invited,
            'token_hash' => \hash('sha256', $id),
            'status' => $status,
            'expires_at' => '9999-12-31',
            ...$ofTheOlderSchema,
        ]);
    }

    /**
     * @param array<string, int|string> $row
     */
    private static function plant(Connection $connection, string $table, array $row): void
    {
        $connection->insert($table, $row + ['created_at' => '2026-12-01', 'updated_at' => '2026-12-01']);
    }

    private static function migrate(Connection $connection, string $direction): void
    {
        $log = new Version20261229075429($connection, new NullLogger());
        $roles = new Version20261229110000($connection, new NullLogger());
        $invitations = new Version20261229170000($connection, new NullLogger());

        foreach ('up' === $direction ? [$log, $roles, $invitations] : [$invitations, $roles, $log] as $migration) {
            'up' === $direction ? $migration->up(new Schema()) : $migration->down(new Schema());

            foreach ($migration->getSql() as $query) {
                $connection->executeStatement($query->getStatement());
            }
        }
    }
}
