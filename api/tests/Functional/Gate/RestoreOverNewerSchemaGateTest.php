<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Gate;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261229075429;
use DoctrineMigrations\Version20261229110000;
use DoctrineMigrations\Version20261229170000;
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
 * server: a dump taken under the schema of two migrations ago is loaded over the current one.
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
     * @param string $through what the dump passes through on its way to the restore
     */
    private function restore(string $through): int
    {
        $script = new Process([
            'bash',
            '-c',
            '. "$1/scripts/deploy/lib/database.sh"; printf %s "$DATABASE_RESTORE"',
            'bash',
            (string) RepositoryRoot::path(),
        ]);
        $script->mustRun();

        return $this->inTheDatabaseContainer(\sprintf(
            'pg_dump -U "$POSTGRES_USER" -Fc "%s" | %s | POSTGRES_DB="%s" sh -c %s',
            $this->olderName,
            $through,
            $this->liveName,
            \escapeshellarg($script->getOutput()),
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

    private static function nameAnOrganization(Connection $connection, string $name): void
    {
        $connection->executeStatement(
            'INSERT INTO organization (id, name, created_at, updated_at) VALUES (gen_random_uuid(), ?, now(), now())',
            [$name],
        );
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
