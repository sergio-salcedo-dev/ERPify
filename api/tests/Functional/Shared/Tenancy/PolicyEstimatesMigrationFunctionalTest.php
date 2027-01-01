<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Tenancy;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Exception\AbortMigration;
use Doctrine\Migrations\Query\Query;
use DoctrineMigrations\Version20261230120000;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The migration that rewrites the policies runs while the workers of the previous release still write.
 *
 * @internal
 */
#[CoversNothing]
final class PolicyEstimatesMigrationFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;

    private const string LOCK_NOT_AVAILABLE = '55P03';

    private Connection $application;

    private Connection $owner;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        require_once \dirname(__DIR__, 4) . '/migrations/2026/Version20261230120000.php';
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

    /** A transaction of the application writes its audit row last, and would hold what this waits for. */
    #[TestWith(['up'])]
    #[TestWith(['down'])]
    #[Test]
    public function theAuditTrailIsLockedLast(string $direction): void
    {
        $locked = [];

        foreach ($this->statements($direction) as $statement) {
            if (1 === \preg_match('/^(?:ALTER POLICY \w+|CREATE INDEX [\w ]+) ON (\w+)/', $statement, $table)) {
                $locked[] = $table[1];
            } elseif (\str_starts_with($statement, 'DROP INDEX')) {
                $locked[] = 'audit_log';
            }
        }

        $this->assertSame(
            ['iam_invitation', 'membership', 'iam_session', 'image', 'audit_log', 'audit_log'],
            $locked,
        );
    }

    #[TestWith(['up'])]
    #[TestWith(['down'])]
    #[Test]
    public function itGivesWayToALongReaderAndLeavesNothingBehind(string $direction): void
    {
        $before = $this->policies();
        $this->application->beginTransaction();
        $this->application->fetchOne('SELECT COUNT(*) FROM audit_log');

        try {
            $this->migrate($direction);
            $this->fail('It waited for as long as the reader read.');
        } catch (DriverException $driverException) {
            $this->assertSame(self::LOCK_NOT_AVAILABLE, $driverException->getSQLState());
            $this->owner->rollBack();
            $this->owner->beginTransaction();
        } finally {
            $this->application->rollBack();
        }

        $this->assertSame($before, $this->policies());
    }

    #[Test]
    public function anUnfinishedIndexIsRefused(): void
    {
        $this->owner->executeStatement(
            'UPDATE pg_index SET indisvalid = false '
            . "WHERE indexrelid = 'audit_log_organization_resource_type_idx'::regclass",
        );

        $this->expectException(AbortMigration::class);

        $this->statements('up');
    }

    /** The migrations of one release share a transaction. */
    #[Test]
    public function itLeavesTheLimitsAsTheyWere(): void
    {
        $limits = "SELECT current_setting('lock_timeout') || ' ' || current_setting('deadlock_timeout')";
        $before = $this->owner->fetchOne($limits);

        $this->migrate('down');
        $this->migrate('up');

        $this->assertSame($before, $this->owner->fetchOne($limits));
    }

    private function migrate(string $direction): void
    {
        foreach ($this->statements($direction) as $statement) {
            $this->owner->executeStatement($statement);
        }
    }

    /**
     * @return list<string>
     */
    private function statements(string $direction): array
    {
        $migration = new Version20261230120000($this->owner, new NullLogger());
        'up' === $direction ? $migration->up(new Schema()) : $migration->down(new Schema());

        return \array_values(\array_map(
            static fn (Query $query): string => $query->getStatement(),
            $migration->getSql(),
        ));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function policies(): array
    {
        return $this->owner->fetchAllAssociative('SELECT tablename, policyname, qual FROM pg_policies ORDER BY 1, 2');
    }
}
