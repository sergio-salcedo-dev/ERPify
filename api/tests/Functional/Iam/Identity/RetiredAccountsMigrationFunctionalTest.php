<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Exception\AbortMigration;
use DoctrineMigrations\Version20261230051300;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The migration over people as an installation can hold them, as the owner that runs it and in a transaction that is
 * rolled back.
 *
 * @internal
 */
#[CoversNothing]
final class RetiredAccountsMigrationFunctionalTest extends KernelTestCase
{
    private Connection $owner;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        require_once \dirname(__DIR__, 4) . '/migrations/2026/Version20261230051300.php';
        $application = self::getContainer()->get(Connection::class);
        $this->assertInstanceOf(Connection::class, $application);

        $this->owner = OwnerConnection::openBeside($application);
        $this->owner->beginTransaction();
        $this->owner->executeStatement('TRUNCATE organization, identity_user, membership CASCADE');
        $this->migrate('down');
    }

    protected function tearDown(): void
    {
        $this->owner->rollBack();
        $this->owner->close();
        parent::tearDown();
    }

    #[Test]
    public function whoeverWasRetiredIsSuspendedWhereTheyWorkedAndTheirAccountIsInService(): void
    {
        $this->person('retired', 'DEACTIVATED', 'ACTIVE', 'ACTIVE');
        $this->person('retired while suspended', 'DEACTIVATED', 'SUSPENDED');
        $this->person('retired of nowhere', 'DEACTIVATED');
        $this->person('working', 'ACTIVE', 'ACTIVE');
        $this->person('suspended', 'ACTIVE', 'SUSPENDED');
        $this->person('withdrawn', 'REVOKED');
        $after = [
            'retired' => 'ACTIVE SUSPENDED,SUSPENDED',
            'retired of nowhere' => 'ACTIVE',
            'retired while suspended' => 'ACTIVE SUSPENDED',
            'suspended' => 'ACTIVE SUSPENDED',
            'withdrawn' => 'REVOKED',
            'working' => 'ACTIVE ACTIVE',
        ];

        $this->migrate('up');
        $this->assertSame($after, $this->people());

        $this->migrate('down');
        $this->assertSame($after, $this->people());

        $this->migrate('up');
        $this->assertSame($after, $this->people());
    }

    /** The previous release may still be serving, and this one cannot read what it would write. */
    #[Test]
    public function nobodyIsRetiredAfterIt(): void
    {
        $this->person('working', 'ACTIVE', 'ACTIVE');
        $this->migrate('up');

        $this->expectException(DriverException::class);
        $this->expectExceptionMessageIsOrContains('identity_user_nobody_is_retired');
        $this->owner->executeStatement("UPDATE identity_user SET status = 'DEACTIVATED'");
    }

    /**
     * Between the statement that suspends and the one that puts accounts in service, whoever is retired by the previous
     * release would be let in without a suspension. So nobody can write the table from the first statement on.
     */
    #[Test]
    public function nobodyCanBeRetiredWhileItRuns(): void
    {
        $this->owner->rollBack();
        $this->owner->beginTransaction();
        $migration = new Version20261230051300($this->owner, new NullLogger());
        $migration->up(new Schema());
        $first = $migration->getSql()[0] ?? null;
        $this->assertNotNull($first);
        $this->owner->executeStatement($first->getStatement());
        $rival = OwnerConnection::openBeside($this->owner);
        $refused = null;

        try {
            $rival->executeStatement("SET lock_timeout = '200ms'");
            $rival->executeStatement('UPDATE identity_user SET status = status');
        } catch (DriverException $driverException) {
            $refused = $driverException->getSQLState();
        } finally {
            $rival->close();
        }

        $this->assertSame('55P03', $refused, 'a retirement could commit between two statements');
    }

    /** The suspension would match nobody, and everybody retired would be let in after it. */
    #[Test]
    public function aRoleThePoliciesFilterLetsNobodyIn(): void
    {
        $this->person('retired', 'DEACTIVATED', 'ACTIVE');
        $this->owner->executeStatement('SET LOCAL ROLE erpify_app');

        try {
            $this->migrate('up');
            $this->fail('it ran for a role the policies filter');
        } catch (AbortMigration $abortMigration) {
            $this->assertStringContainsString('BYPASSRLS', $abortMigration->getMessage());
        }

        $this->owner->executeStatement('RESET ROLE');
        $this->assertSame(['retired' => 'DEACTIVATED ACTIVE'], $this->people());
    }

    /** @return array<mixed, mixed> */
    private function people(): array
    {
        return $this->owner->fetchAllKeyValue(
            "SELECT u.email, concat_ws(' ', u.status, string_agg(m.status, ',')) FROM identity_user u "
            . 'LEFT JOIN membership m ON m.user_id = u.id GROUP BY u.id ORDER BY u.email COLLATE "C"',
        );
    }

    /** One membership for each status, each in an organization of its own. */
    private function person(string $name, string $status, string ...$memberships): void
    {
        $id = Uuid::generate();
        $this->owner->executeStatement(
            'INSERT INTO identity_user (id, email, status, failed_attempts, created_at, updated_at) '
            . 'VALUES (?, ?, ?, 0, now(), now())',
            [$id, $name, $status],
        );

        foreach ($memberships as $membership) {
            $organizationId = Uuid::generate();
            $this->owner->executeStatement(
                "INSERT INTO organization (id, name, created_at, updated_at) VALUES (?, 'Migrated', now(), now())",
                [$organizationId],
            );
            $this->owner->executeStatement(
                'INSERT INTO membership (id, user_id, organization_id, status, created_at, updated_at) '
                . 'VALUES (?, ?, ?, ?, now(), now())',
                [Uuid::generate(), $id, $organizationId, $membership],
            );
        }
    }

    private function migrate(string $direction): void
    {
        $migration = new Version20261230051300($this->owner, new NullLogger());
        'up' === $direction ? $migration->up(new Schema()) : $migration->down(new Schema());

        foreach ($migration->getSql() as $query) {
            $this->owner->executeStatement($query->getStatement());
        }
    }
}
