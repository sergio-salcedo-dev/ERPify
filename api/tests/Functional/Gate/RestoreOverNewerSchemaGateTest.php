<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Gate;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261229075429;
use DoctrineMigrations\Version20261229110000;
use DoctrineMigrations\Version20261229170000;
use DoctrineMigrations\Version20261230051300;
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
 *
 * @SuppressWarnings("PHPMD.ExcessiveClassLength") the schemas and rows a real server is asked about are written out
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
        require_once \dirname(__DIR__, 3) . '/migrations/2026/Version20261230051300.php';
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
     * in the same shape: the older one kept the roles in the account and the address of an invitation in another table,
     * and could retire an account, which is then said to be suspended where it was a member.
     */
    #[Test]
    public function whoAnOlderDumpLetsBackInIsSaid(): void
    {
        [$organization, $person, $invited, $withdrawn, $joined, $accepted, $retired] = \array_map(
            Uuid::generate(...),
            \range(1, 7),
        );
        self::nameAnOrganization($this->live, "Of\nboth", $organization);
        self::plantAnAccount($this->live, $invited, 'INVITED');
        self::plantAnInvitation($this->live, $withdrawn, $organization, $invited, 'REVOKED');
        self::plantAnInvitation($this->live, $accepted, $organization, $joined, 'ACCEPTED');
        $older = OwnerConnection::openBeside($this->live, $this->olderName);
        self::nameAnOrganization($older, 'Of both', $organization);
        self::plantAnAccount($older, $person, 'ACTIVE', ['roles' => '["VIEWER","ADMIN"]']);
        self::plantAMembership($older, $person, $organization);
        self::plantAnAccount($older, $retired, 'DEACTIVATED', ['roles' => '["VIEWER"]']);
        self::plantAMembership($older, $retired, $organization);

        foreach ([$withdrawn => $invited, $accepted => $joined] as $invitation => $whom) {
            self::plantAnAccount($older, $whom, 'INVITED', ['roles' => '["VIEWER"]']);
            self::plantAMembership($older, $whom, $organization);
            self::plantAnInvitation($older, $invitation, $organization, $whom, 'SENT', [
                'provisions_identity' => 'true',
            ]);
        }
        $older->close();

        $before = $this->whatIsLive('ACCESS_STATE');
        $this->assertStringContainsString("organization\t" . $organization . "\t-\tOf both\n", $before);
        $this->assertSame(0, $this->restore('cat'));
        self::migrate($this->live, 'up');
        $after = $this->whatIsLive('ACCESS_STATE');

        $said = $this->differences($before, $after);
        $open = 'open until 9999-12-31 00:00:00';

        $quoted = \preg_quote(' in ' . $organization . ' (Of both): ', '/');
        $lines = [
            'organization \S+: Of today',
            'account ' . $person . ': ACTIVE',
            'membership ' . $person . $quoted . 'ACTIVE, ADMIN, VIEWER',
            'account ' . $retired . ': ACTIVE',
            'membership ' . $retired . $quoted . 'SUSPENDED, VIEWER',
            'invitation ' . $withdrawn . $quoted . 'REVOKED -> ' . $open,
            'invitation ' . $accepted . $quoted . 'ACCEPTED by ' . $joined . ', membership absent -> ' . $open,
        ];

        foreach ($lines as $line) {
            $this->assertMatchesRegularExpression('/^    ' . $line . '$/m', $said);
        }
        $this->assertStringNotContainsString('account ' . $invited, $said);
        $this->assertSame('', $this->differences($after, $after));
    }

    /** The last time of each account that is still there, in whichever organizations it was written down. */
    #[Test]
    public function theAccountsSecuredAreReadFromTheTrail(): void
    {
        [$organization, $person, $erased] = [Uuid::generate(), Uuid::generate(), Uuid::generate()];
        self::nameAnOrganization($this->live, 'Anywhere', $organization);
        self::plantAnAccount($this->live, $person, 'ACTIVE');
        self::plantAnAuditRow($this->live, 'ACCOUNT_SECURED', $person, '2026-12-02 10:00:00+00', $organization);
        self::plantAnAuditRow($this->live, 'ACCOUNT_SECURED', $person, '2026-12-03 12:00:00+02', null);
        self::plantAnAuditRow($this->live, 'ACCOUNT_SECURED', $erased, '2026-12-03 12:00:00+02', null);
        self::plantAnAuditRow($this->live, 'SECOND_FACTOR_RESET', $person, '2026-12-01 10:00:00+00', $organization);

        \preg_match_all('/^(?:secured|factor-reset)\t.*$/m', $this->whatIsLive('ACCESS_STATE'), $acts);
        \sort($acts[0]);

        $this->assertSame(
            [
                "factor-reset\t" . $person . "\t-\t2026-12-01 10:00:00.000000",
                "secured\t" . $person . "\t-\t2026-12-03 10:00:00.000000",
            ],
            $acts[0],
        );
    }

    /** Asked of the dump before it is migrated, so of both shapes. */
    #[Test]
    public function whichDatabaseIsTheNewerOneIsReadInBothShapes(): void
    {
        $this->assertSame("latest\t\n", $this->whatIsLive('ACCESS_LATEST', $this->olderName));

        $older = OwnerConnection::openBeside($this->live, $this->olderName);
        self::plantAnEvent($older, '2026-12-03 12:00:00+02');
        $older->close();
        self::plantAnEvent($this->live, '2026-12-02 10:00:00+00');

        $this->assertSame(
            "latest\t2026-12-03 10:00:00.000000\n",
            $this->whatIsLive('ACCESS_LATEST', $this->olderName),
        );
        $this->assertStringStartsWith("latest\t2026-12-02 10:00:00.000000\n", $this->whatIsLive('ACCESS_STATE'));
    }

    #[Test]
    public function aDatabaseWithNothingInItLetsNobodyIn(): void
    {
        $this->assertSame("end\n", $this->whatIsLive('ACCESS_STATE', 'postgres'));
    }

    /** One of a shape the statement does not know is refused, so that it is never taken for a shorter list. */
    #[Test]
    public function aDatabaseOfAnotherShapeIsAnError(): void
    {
        $this->live->executeStatement('ALTER TABLE membership DROP COLUMN status CASCADE');

        $this->assertSame(3, $this->ask('ACCESS_STATE', $this->liveName));
    }

    /**
     * @param string $statement the variable of the script that holds it
     */
    private function whatIsLive(string $statement, ?string $database = null): string
    {
        $this->assertSame(0, $this->ask($statement, $database ?? $this->liveName));

        $said = $this->server->fetchOne('SELECT string_agg(line, chr(10) ORDER BY number) FROM said');
        $this->assertIsString($said);

        return $said . "\n";
    }

    private function ask(string $statement, string $database): int
    {
        $file = '/tmp/' . $database . '.said';
        $status = $this->inTheDatabaseContainer(\sprintf(
            'printf %%s %s | psql -X -q -At -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "%s" -f - > %s',
            \escapeshellarg(self::ofTheScripts('access.sh', 'printf %s "$' . $statement . '"')),
            $database,
            $file,
        ));
        $this->server->executeStatement('DROP TABLE IF EXISTS said');
        $this->server->executeStatement('CREATE TEMP TABLE said (number serial, line text)');
        $this->server->executeStatement(\sprintf(
            "COPY said (line) FROM PROGRAM 'cat %1\$s; rm %1\$s' "
            . "(FORMAT csv, NULL E'\\x03', DELIMITER E'\\x01', QUOTE E'\\x02')",
            $file,
        ));

        return $status;
    }

    private function differences(string $before, string $after): string
    {
        return self::ofTheScripts(
            'access.sh',
            'access_differences <(printf %s "$2") <(printf %s "$3")',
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

    private static function plantAnAuditRow(
        Connection $connection,
        string $action,
        string $person,
        string $occurredOn,
        ?string $organization,
    ): void {
        $connection->insert('audit_log', [
            'id' => Uuid::generate(),
            'level' => 'security',
            'action' => $action,
            'actor_type' => 'system',
            'resource_type' => 'User',
            'resource_id' => $person,
            'metadata' => '{}',
            'occurred_on' => $occurredOn,
            'organization_id' => $organization,
        ]);
    }

    private static function plantAnEvent(Connection $connection, string $recordedOn): void
    {
        $connection->insert('event_store', [
            'event_id' => Uuid::generate(),
            'aggregate_id' => Uuid::generate(),
            'tenant_id' => $connection->fetchOne('SELECT id FROM organization'),
            'aggregate_type' => 'Any.thing',
            'aggregate_version' => 1,
            'event_name' => 'any.thing',
            'payload' => '{}',
            'metadata' => '{}',
            'occurred_on' => $recordedOn,
            'recorded_on' => $recordedOn,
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
        $retired = new Version20261230051300($connection, new NullLogger());
        $inOrder = [$log, $roles, $invitations, $retired];

        foreach ('up' === $direction ? $inOrder : \array_reverse($inOrder) as $migration) {
            'up' === $direction ? $migration->up(new Schema()) : $migration->down(new Schema());

            $connection->transactional(static function () use ($connection, $migration): void {
                foreach ($migration->getSql() as $query) {
                    $connection->executeStatement($query->getStatement());
                }
            });
        }
    }
}
