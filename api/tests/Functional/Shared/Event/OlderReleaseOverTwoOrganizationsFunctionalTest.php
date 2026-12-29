<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Event;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Exception\AbortMigration;
use DoctrineMigrations\Version20261229120000;
use Erpify\Shared\Event\Infrastructure\Projection\DbalProjectionCheckpointStore;
use Erpify\Shared\Tenancy\Infrastructure\Dbal\RowSecuritySetting;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * What the database answers to a release that never names the events it projects: a session of its own, held to the
 * application's role and without the settings this release keeps on every connection it opens.
 *
 * @internal
 */
#[CoversNothing]
final class OlderReleaseOverTwoOrganizationsFunctionalTest extends KernelTestCase
{
    private const string PROJECTION = 'older_release_probe';

    private Connection $application;

    private Connection $older;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        require_once \dirname(__DIR__, 4) . '/migrations/2026/Version20261229120000.php';
        $application = self::getContainer()->get(Connection::class);
        $this->assertInstanceOf(Connection::class, $application);
        $this->application = $application;

        $this->older = OwnerConnection::openBeside($application);
        $this->older->beginTransaction();
        $this->older->executeStatement('TRUNCATE organization CASCADE');
    }

    protected function tearDown(): void
    {
        $this->older->rollBack();
        $this->older->close();
        parent::tearDown();
    }

    #[Test]
    public function overOneOrganizationItAdvances(): void
    {
        $this->organizations(1);

        $this->assertNull($this->setting(), 'the premise: this session was never told');
        $this->assertSame(7, $this->advanced(7));
    }

    #[Test]
    public function overTwoItIsRefusedAndTheCheckpointStays(): void
    {
        $this->organizations(2);
        $this->checkpointAt(3);

        try {
            $this->older->transactional(fn () => $this->store()->advance(self::PROJECTION, 7));
            $this->fail('An older release moved a checkpoint over two organizations.');
        } catch (DriverException $driverException) {
            $this->assertSame('55000', $driverException->getSQLState());
            $this->assertStringContainsString('more than one organization', $driverException->getMessage());
        }

        $this->assertSame(3, $this->store()->lockAndRead(self::PROJECTION));
    }

    #[Test]
    public function overTwoItMayStillGoBackToBeRebuilt(): void
    {
        $this->organizations(2);
        $this->checkpointAt(3);

        $this->store()->reset(self::PROJECTION);

        $this->assertSame(0, $this->store()->lockAndRead(self::PROJECTION));
    }

    /** The setting is sent with the first statement of a connection, and stands empty when nothing is projected. */
    #[Test]
    public function thisReleaseIsToldApartByWhatItKeepsOnEveryConnection(): void
    {
        $held = $this->application->fetchOne(
            'SELECT current_setting(?, true)',
            [RowSecuritySetting::PROJECTED_EVENTS],
        );
        $this->assertSame('', $held);

        $this->organizations(2);
        $this->older->executeStatement(\sprintf("SET %s = ''", RowSecuritySetting::PROJECTED_EVENTS));
        $this->assertSame(7, $this->advanced(7));
    }

    #[Test]
    public function theGuardIsNotTakenAwayWhileThereAreTwo(): void
    {
        $this->organizations(2);

        try {
            $this->migrate('down');
            $this->fail('The guard was taken away from two organizations.');
        } catch (AbortMigration $abortMigration) {
            $this->assertStringContainsString('more than one organization', $abortMigration->getMessage());
        }

        $this->assertSame(1, $this->guards());
    }

    #[Test]
    public function overOneItComesOffAndGoesBack(): void
    {
        $this->organizations(1);

        $this->migrate('down');
        $this->assertSame(0, $this->guards());

        $this->migrate('up');
        $this->assertSame(1, $this->guards());
    }

    private function organizations(int $count): void
    {
        for ($i = 0; $i < $count; ++$i) {
            $this->older->executeStatement(
                'INSERT INTO organization (id, name, created_at, updated_at) VALUES (?, ?, now(), now())',
                [Uuid::generate(), 'Organization ' . $i],
            );
        }
    }

    private function advanced(int $sequence): int
    {
        $this->checkpointAt(0);
        $this->store()->advance(self::PROJECTION, $sequence);

        return $this->store()->lockAndRead(self::PROJECTION);
    }

    private function checkpointAt(int $sequence): void
    {
        $this->older->executeStatement(
            'INSERT INTO projection_checkpoint (name, last_sequence, updated_at) VALUES (?, ?, now())',
            [self::PROJECTION, $sequence],
        );
        $role = $this->application->fetchOne('SELECT quote_ident(current_user)');
        $this->assertIsString($role);
        $this->older->executeStatement('SET LOCAL ROLE ' . $role);
    }

    private function store(): DbalProjectionCheckpointStore
    {
        return new DbalProjectionCheckpointStore($this->older);
    }

    private function setting(): mixed
    {
        return $this->older->fetchOne('SELECT current_setting(?, true)', [RowSecuritySetting::PROJECTED_EVENTS]);
    }

    private function guards(): mixed
    {
        return $this->older->fetchOne(
            "SELECT COUNT(*) FROM pg_trigger WHERE tgrelid = 'projection_checkpoint'::regclass AND NOT tgisinternal",
        );
    }

    /**
     * @param 'down'|'up' $direction
     */
    private function migrate(string $direction): void
    {
        $migration = new Version20261229120000($this->older, new NullLogger());
        $migration->{$direction}(new Schema());

        foreach ($migration->getSql() as $query) {
            $this->older->executeStatement($query->getStatement());
        }
    }
}
