<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Event;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Exception\AbortMigration;
use DoctrineMigrations\Version20261229075429;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Runs the migration that holds the event log to its organizations, down and up, over the rows a log may hold when it
 * arrives: those it takes come out as they were, and those it cannot place stop it by the name of their aggregate.
 *
 * @internal
 */
#[CoversNothing]
final class EventStoreOrganizationMigrationFunctionalTest extends KernelTestCase
{
    private Connection $owner;

    private string $organization;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        require_once \dirname(__DIR__, 4) . '/migrations/2026/Version20261229075429.php';
        $application = self::getContainer()->get(Connection::class);
        $this->assertInstanceOf(Connection::class, $application);

        $this->organization = Uuid::generate();
        $this->owner = OwnerConnection::openBeside($application);
        $this->owner->beginTransaction();
        $this->owner->executeStatement('TRUNCATE event_store');
        $this->owner->executeStatement(
            "INSERT INTO organization (id, name, created_at, updated_at) VALUES (?, 'Migrated', now(), now())",
            [$this->organization],
        );
    }

    protected function tearDown(): void
    {
        $this->owner->rollBack();
        $this->owner->close();
        parent::tearDown();
    }

    #[Test]
    public function theRowsOfALogComeOutAsTheyWere(): void
    {
        $this->migrate('down');
        $this->assertSame([false, 0], $this->protection(), 'the premise: nothing holds it');

        foreach (['Backoffice.Bank', 'Backoffice.BankAccount', 'Iam.Invitation', 'Purchasing.Order'] as $type) {
            $this->plant($type, $this->organization);
        }

        foreach (['Iam.Identity', 'Iam.Session', 'Shared.Image'] as $type) {
            $this->plant($type, null);
        }

        $before = $this->rows();
        $this->migrate('up');

        $this->assertSame([true, 3], $this->protection());
        $this->assertCount(7, $before);
        $this->assertSame($before, $this->rows());
    }

    #[Test]
    public function anAggregateNobodyListedStopsItByItsName(): void
    {
        $this->migrate('down');
        $this->plant('Purchasing.Order', null);
        $this->plant('Purchasing.Order', null);
        $this->plant('Iam.Session', $this->organization);

        $this->assertRefused('3 event(s) name no organization', 'Iam.Session (1), Purchasing.Order (2).', 3);
    }

    #[Test]
    public function anOrganizationThatDoesNotExistStopsIt(): void
    {
        $this->migrate('down');
        $missing = Uuid::generate();
        $this->plant('Backoffice.Bank', $missing);
        $this->plant('Backoffice.Bank', $this->organization);

        $this->assertRefused('1 event(s) name an organization', $missing . ' (1).', 1);
    }

    /**
     * What stops it says how many there are and of what, and gives a query that lists them.
     */
    private function assertRefused(string $count, string $values, int $listed): void
    {
        try {
            $this->migrate('up');
        } catch (AbortMigration $abortMigration) {
            $message = $abortMigration->getMessage();
            $this->assertStringContainsString($count, $message);
            $this->assertStringContainsString($values, $message);
            $this->assertStringContainsString('make db.test.reset', $message);
            $this->assertSame(1, \preg_match('/SELECT .+?;/', $message, $query));
            $this->assertCount($listed, $this->owner->fetchAllAssociative($query[0]));

            return;
        }

        $this->fail('The migration ran.');
    }

    /**
     * @return list<mixed> whether the policies bind, and how many there are
     */
    private function protection(): array
    {
        return $this->owner->fetchNumeric(
            'SELECT relrowsecurity AND relforcerowsecurity, '
            . '(SELECT COUNT(*) FROM pg_policy WHERE polrelid = c.oid) '
            . "FROM pg_class c WHERE oid = 'event_store'::regclass",
        ) ?: [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(): array
    {
        return $this->owner->fetchAllAssociative('SELECT * FROM event_store ORDER BY sequence');
    }

    private function plant(string $type, ?string $organizationId): void
    {
        $this->owner->executeStatement(
            'INSERT INTO event_store (event_id, aggregate_id, aggregate_type, aggregate_version, event_name, '
            . "payload, metadata, tenant_id, occurred_on, recorded_on) VALUES (?, ?, ?, 1, 'planted', '{}', '{}', ?, "
            . 'now(), now())',
            [Uuid::generate(), Uuid::generate(), $type, $organizationId],
        );
    }

    private function migrate(string $direction): void
    {
        $migration = new Version20261229075429($this->owner, new NullLogger());
        'up' === $direction ? $migration->up(new Schema()) : $migration->down(new Schema());

        foreach ($migration->getSql() as $query) {
            $this->owner->executeStatement($query->getStatement());
        }
    }
}
