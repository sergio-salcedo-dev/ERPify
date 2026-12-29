<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Audit;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Exception\AbortMigration;
use DoctrineMigrations\Version20261229014252;
use DoctrineMigrations\Version20261229075429;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Runs the migration that gives the trail its organizations, down and up, over rows of each kind: what it decides about
 * the rows that were there is seen by no other test, because the suite's database is migrated empty.
 *
 * In one transaction of the owner's, rolled back, which holds the table against every other session meanwhile.
 *
 * @internal
 */
#[CoversNothing]
final class AuditTrailAttributionMigrationTest extends KernelTestCase
{
    private Connection $owner;

    private string $only;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $application = self::getContainer()->get(Connection::class);
        $this->assertInstanceOf(Connection::class, $application);

        $this->only = Uuid::generate();
        $this->owner = OwnerConnection::openBeside($application);
        $this->owner->beginTransaction();
        $this->owner->executeStatement('TRUNCATE organization CASCADE');
        $this->seat($this->only);
    }

    protected function tearDown(): void
    {
        $this->owner->rollBack();
        $this->owner->close();
        parent::tearDown();
    }

    #[Test]
    public function theRowsOfAnAccountAndOfAChangeTakeTheOnlyOrganizationAndTheRestStayNobodys(): void
    {
        $this->migrate('down');
        $this->plantOneOfEachKind();

        $this->migrate('up');

        $this->assertSame([
            'activity of anonymous' => null,
            'activity of api_key' => $this->only,
            'activity of system' => null,
            'activity of user' => $this->only,
            'change of anonymous' => $this->only,
            'change of system' => $this->only,
            'change of user' => $this->only,
            'security of anonymous' => null,
            'security of system' => null,
            'security of user' => $this->only,
        ], $this->owner->fetchAllKeyValue('SELECT action, organization_id FROM audit_log ORDER BY action COLLATE "C"'));
    }

    /** A lockout is written while nobody is signed in, and is about somebody the organization knows. */
    #[Test]
    public function aRowAboutAMemberIsTheOrganizationsWhoeverWroteIt(): void
    {
        $member = Uuid::generate();
        $this->owner->insert('membership', [
            'id' => Uuid::generate(),
            'user_id' => $member,
            'organization_id' => $this->only,
            'created_at' => '2026-07-01 10:00:00+00',
            'updated_at' => '2026-07-01 10:00:00+00',
        ]);
        $this->migrate('down');
        $this->plant('security', 'anonymous', [
            'action' => 'member',
            'resource_type' => 'User',
            'resource_id' => $member,
        ]);
        $this->plant('security', 'anonymous', [
            'action' => 'other',
            'resource_type' => 'Bank',
            'resource_id' => $member,
        ]);
        $this->plant('security', 'system', [
            'action' => 'stranger',
            'resource_type' => 'User',
            'resource_id' => Uuid::generate(),
        ]);

        $this->migrate('up');

        $this->assertSame(
            ['member' => $this->only, 'other' => null, 'stranger' => null],
            $this->owner->fetchAllKeyValue('SELECT action, organization_id FROM audit_log ORDER BY action COLLATE "C"'),
        );
    }

    #[Test]
    public function itRefusesToGuessBetweenTwoOrganizations(): void
    {
        $this->migrate('down');
        $this->plantOneOfEachKind();
        $this->seat(Uuid::generate());

        $this->expectException(AbortMigration::class);
        $this->migrate('up');
    }

    #[Test]
    public function itAsksForNoOrganizationWhereNoRowNeedsOne(): void
    {
        $this->migrate('down');
        $this->plant('security', 'anonymous');
        $this->owner->executeStatement('DELETE FROM organization');

        $this->migrate('up');

        $this->assertNull($this->owner->fetchOne('SELECT organization_id FROM audit_log'));
    }

    #[Test]
    public function itDoesNotGoBackWithTwoOrganizations(): void
    {
        $this->owner->executeStatement("SELECT set_config('app.organization_id', ?, true)", [$this->only]);
        $this->plant('security', 'user');
        $this->seat(Uuid::generate());

        $this->expectException(AbortMigration::class);
        $this->migrate('down');
    }

    private function seat(string $organizationId): void
    {
        $this->owner->executeStatement(
            "INSERT INTO organization (id, name, created_at, updated_at) VALUES (?, 'Audit', now(), now())",
            [$organizationId],
        );
    }

    private function plantOneOfEachKind(): void
    {
        foreach (['activity', 'security', 'change'] as $level) {
            foreach (['anonymous', 'system', 'user'] as $actorType) {
                $this->plant($level, $actorType);
            }
        }

        $this->plant('activity', 'api_key');
    }

    /**
     * @param array<string, string> $columns
     */
    private function plant(string $level, string $actorType, array $columns = []): void
    {
        $this->owner->insert('audit_log', [
            'id' => Uuid::generate(),
            'level' => $level,
            'action' => $level . ' of ' . $actorType,
            'actor_type' => $actorType,
            'actor_id' => \in_array($actorType, ['anonymous', 'system'], true) ? null : Uuid::generate(),
            'metadata' => '{}',
            'occurred_on' => '2026-07-01 10:00:00+00',
            ...$columns,
        ]);
    }

    private function migrate(string $direction): void
    {
        $migrations = \dirname(__DIR__, 4) . '/migrations/2026/';

        if ('down' === $direction) {
            // The policies of the event log call a function of this one, so they come down first.
            require_once $migrations . 'Version20261229075429.php';
            $this->execute(new Version20261229075429($this->owner, new NullLogger()), $direction);
        }

        require_once $migrations . 'Version20261229014252.php';
        $this->execute(new Version20261229014252($this->owner, new NullLogger()), $direction);
    }

    private function execute(AbstractMigration $migration, string $direction): void
    {
        'up' === $direction ? $migration->up(new Schema()) : $migration->down(new Schema());

        foreach ($migration->getSql() as $query) {
            /** @var array<string, string> $parameters */
            $parameters = $query->getParameters();
            $this->owner->executeStatement($query->getStatement(), $parameters);
        }
    }
}
