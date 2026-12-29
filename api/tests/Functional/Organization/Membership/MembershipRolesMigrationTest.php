<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Organization\Membership;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Exception\AbortMigration;
use DoctrineMigrations\Version20261229075243;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The migration over people in every state an installation can hold, as the owner that runs it and in a transaction
 * that is rolled back.
 *
 * @internal
 */
#[CoversNothing]
final class MembershipRolesMigrationTest extends KernelTestCase
{
    private Connection $owner;

    private string $organizationId;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $application = self::getContainer()->get(Connection::class);
        $this->assertInstanceOf(Connection::class, $application);

        $this->owner = OwnerConnection::openBeside($application);
        $this->owner->beginTransaction();
        $this->owner->executeStatement('TRUNCATE organization, identity_user CASCADE');
        $this->owner->executeStatement('TRUNCATE membership, iam_invitation');
        $this->organizationId = $this->organization();
    }

    protected function tearDown(): void
    {
        $this->owner->rollBack();
        $this->owner->close();
        parent::tearDown();
    }

    #[Test]
    public function theRolesAndTheSuspensionMoveToTheMembershipAndNobodyWhoCouldNotWorkCanAfter(): void
    {
        $this->migrate('down');
        $this->person('active', 'ACTIVE', '["ADMIN", "EDITOR"]');
        $this->person('suspended', 'SUSPENDED', '["MANAGER"]');
        $this->person('invited', 'INVITED', '["VIEWER"]');
        $this->person('closed', 'DEACTIVATED', '["MANAGER"]');
        $this->person('suspended of nowhere', 'SUSPENDED', '["ADMIN"]', member: false);
        $this->membershipOf(Uuid::generate());

        $this->migrate('up');

        $this->assertSame([
            'active' => 'ACTIVE ACTIVE ["ADMIN", "EDITOR"]',
            'closed' => 'DEACTIVATED ACTIVE ["MANAGER"]',
            'invited' => 'INVITED ACTIVE ["VIEWER"]',
            'suspended' => 'ACTIVE SUSPENDED ["MANAGER"]',
            'suspended of nowhere' => 'DEACTIVATED',
        ], $this->peopleWithTheirMembership());
        $this->assertSame(['SUSPENDED []'], $this->owner->fetchFirstColumn(
            "SELECT status || ' ' || roles FROM membership WHERE user_id NOT IN (SELECT id FROM identity_user)",
        ));
    }

    /** What the previous version inserts names neither column. */
    #[Test]
    public function aMembershipThatDoesNotSayHasNoRole(): void
    {
        $this->membershipOf(Uuid::generate());

        $this->assertSame(
            ['ACTIVE' => '[]'],
            $this->owner->fetchAllKeyValue('SELECT status, roles FROM membership'),
        );
    }

    #[Test]
    public function goingBackGivesEverybodyTheirRolesAndSuspensionBack(): void
    {
        $this->migrate('down');
        $before = [
            'active' => 'ACTIVE ["ADMIN", "EDITOR"]',
            'invited' => 'INVITED ["VIEWER"]',
            'nobody' => 'REVOKED []',
            'suspended' => 'SUSPENDED ["MANAGER"]',
        ];
        $this->person('active', 'ACTIVE', '["ADMIN", "EDITOR"]');
        $this->person('invited', 'INVITED', '["VIEWER"]');
        $this->person('nobody', 'REVOKED', '[]', member: false);
        $this->person('suspended', 'SUSPENDED', '["MANAGER"]');

        $this->migrate('up');
        $this->migrate('down');

        $this->assertSame($before, $this->owner->fetchAllKeyValue(
            "SELECT email, status || ' ' || roles FROM identity_user ORDER BY email COLLATE \"C\"",
        ));

        $this->migrate('up');

        $this->assertSame('ACTIVE SUSPENDED ["MANAGER"]', $this->peopleWithTheirMembership()['suspended'] ?? null);
    }

    #[Test]
    public function itDoesNotGoBackWithTwoOrganizations(): void
    {
        $this->organization();

        $this->expectException(AbortMigration::class);
        $this->migrate('down');
    }

    /** @return array<mixed, mixed> */
    private function peopleWithTheirMembership(): array
    {
        return $this->owner->fetchAllKeyValue(
            "SELECT u.email, concat_ws(' ', u.status, m.status, m.roles) FROM identity_user u "
            . 'LEFT JOIN membership m ON m.user_id = u.id ORDER BY u.email COLLATE "C"',
        );
    }

    private function organization(): string
    {
        $id = Uuid::generate();
        $this->owner->executeStatement(
            "INSERT INTO organization (id, name, created_at, updated_at) VALUES (?, 'Migrated', now(), now())",
            [$id],
        );

        return $id;
    }

    /** @SuppressWarnings("PHPMD.BooleanArgumentFlag") a person with a membership, or with none */
    private function person(string $name, string $status, string $roles, bool $member = true): void
    {
        $id = Uuid::generate();
        $this->owner->executeStatement(
            'INSERT INTO identity_user (id, email, roles, status, failed_attempts, created_at, updated_at) '
            . 'VALUES (?, ?, ?, ?, 0, now(), now())',
            [$id, $name, $roles, $status],
        );

        if ($member) {
            $this->membershipOf($id);
        }
    }

    private function membershipOf(string $userId): void
    {
        $this->owner->executeStatement(
            'INSERT INTO membership (id, user_id, organization_id, created_at, updated_at) '
            . 'VALUES (?, ?, ?, now(), now())',
            [Uuid::generate(), $userId, $this->organizationId],
        );
    }

    private function migrate(string $direction): void
    {
        require_once \dirname(__DIR__, 4) . '/migrations/2026/Version20261229075243.php';

        $migration = new Version20261229075243($this->owner, new NullLogger());
        'up' === $direction ? $migration->up(new Schema()) : $migration->down(new Schema());

        foreach ($migration->getSql() as $query) {
            $this->owner->executeStatement($query->getStatement());
        }
    }
}
