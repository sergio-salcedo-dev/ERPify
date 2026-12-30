<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Organization\Membership;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Exception\AbortMigration;
use DoctrineMigrations\Version20261229110000;
use DoctrineMigrations\Version20261229170000;
use DoctrineMigrations\Version20261230051300;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Support\Database\OwnerConnection;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\RecordingLogger;
use Override;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The migration over people in every state an installation can hold, as the owner that runs it and in a transaction
 * that is rolled back.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the migration, the later one it runs over and the people it reads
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
        require_once \dirname(__DIR__, 4) . '/migrations/2026/Version20261229170000.php';
        require_once \dirname(__DIR__, 4) . '/migrations/2026/Version20261230051300.php';
        $application = self::getContainer()->get(Connection::class);
        $this->assertInstanceOf(Connection::class, $application);

        $this->owner = OwnerConnection::openBeside($application);
        $this->owner->beginTransaction();
        $this->owner->executeStatement('TRUNCATE organization, identity_user CASCADE');
        $this->owner->executeStatement('TRUNCATE membership, iam_invitation, identity_owed_administrator_alert');
        $this->organizationId = $this->organization();
        // It refuses a status this one writes, so it is the first to go back.
        $this->apply(new Version20261230051300($this->owner, new NullLogger()), 'down');
        // It changes the view this one makes.
        $this->apply(new Version20261229170000($this->owner, new NullLogger()), 'down');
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

    /**
     * The previous version reads the counters and no owed row of a sign-in lock. It would never send an alert left as a
     * row, and would send one to the administrators for everybody whose lockouts only this version counts.
     */
    #[Test]
    public function goingBackOwesTheAlertsInFlightAgainAndNoneThatWasNeverOwed(): void
    {
        $this->migrate('down');
        $this->person('administrator owed', 'ACTIVE', '["ADMIN"]');
        $this->person('administrator told', 'ACTIVE', '["ADMIN"]');
        $this->person('viewer', 'ACTIVE', '["VIEWER"]');
        $this->person('of nowhere', 'INVITED', '[]', member: false);
        $this->migrate('up');
        $this->owner->executeStatement(
            'UPDATE identity_user SET lockout_seq = 3, lockout_reported_seq = 3, lockout_alerted_at = now()',
        );
        $this->owner->executeStatement(
            "UPDATE identity_user SET lockout_reported_seq = 1 WHERE email IN ('viewer', 'of nowhere')",
        );
        $this->owe('administrator owed', 'sign-in-lock');
        $this->owe('administrator told', 'factor-reset');

        $this->migrate('down');

        $this->assertSame(
            [
                'administrator owed' => '3 2 never',
                'administrator told' => '3 3 before',
                'of nowhere' => '3 3 before',
                'viewer' => '3 3 before',
            ],
            $this->owner->fetchAllKeyValue(
                "SELECT email, concat_ws(' ', privileged_lockout_seq, privileged_lockout_reported_seq, "
                . "CASE WHEN privileged_lockout_alerted_at IS NULL THEN 'never' ELSE 'before' END) "
                . 'FROM identity_user ORDER BY email COLLATE "C"',
            ),
        );
        $this->assertSame(
            ['factor-reset'],
            $this->owner->fetchFirstColumn('SELECT kind FROM identity_owed_administrator_alert'),
        );
    }

    /**
     * The tables force their policies on whoever does not bypass them, so the copy would match nobody and the roles
     * would be dropped after it.
     */
    #[Test]
    public function aRoleThePoliciesFilterMovesNothing(): void
    {
        foreach (['down', 'up'] as $direction) {
            $this->owner->executeStatement('SET LOCAL ROLE erpify_app');

            try {
                $this->migrate($direction);
                $this->fail("Expected {$direction}() to be refused.");
            } catch (AbortMigration $abortMigration) {
                $this->assertStringContainsString('BYPASSRLS', $abortMigration->getMessage());
            }

            $this->owner->executeStatement('RESET ROLE');
        }
    }

    /** Whatever the cause, roles the copy did not carry are not dropped: here a trigger undoes it. */
    #[Test]
    public function theRolesAreNotDroppedWhenTheCopyDoesNotSayTheSame(): void
    {
        $this->migrate('down');
        $this->person('active', 'ACTIVE', '["ADMIN"]');
        $this->owner->executeStatement(
            'CREATE FUNCTION pg_temp.lose() RETURNS trigger LANGUAGE plpgsql '
            . "AS 'BEGIN NEW.roles := ''[]''; RETURN NEW; END'",
        );
        $this->owner->executeStatement(
            'CREATE TRIGGER lose BEFORE UPDATE ON membership FOR EACH ROW EXECUTE FUNCTION pg_temp.lose()',
        );

        $this->expectException(DriverException::class);
        $this->expectExceptionMessageIsOrContains('the roles were not dropped');
        $this->migrate('up');
    }

    #[Test]
    public function itSaysHowManyAccountsLoseTheirRoles(): void
    {
        $this->migrate('down');
        $this->person('of nowhere', 'ACTIVE', '["ADMIN"]', member: false);
        $this->person('withdrawn', 'REVOKED', '[]', member: false);
        $this->person('member', 'ACTIVE', '["VIEWER"]');
        $logger = new RecordingLogger();

        $this->migrate('up', $logger);

        $this->assertStringContainsString(
            '1 account(s) belong to no organization',
            \implode(' ', \array_column($logger->records, 'message')),
        );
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

    private function owe(string $name, string $kind): void
    {
        $this->owner->executeStatement(
            'INSERT INTO identity_owed_administrator_alert '
            . '(id, user_id, kind, created_at, attempts, next_attempt_at, organization_id) '
            . 'SELECT ?, id, ?, now(), 0, now(), ? FROM identity_user WHERE email = ?',
            [Uuid::generate(), $kind, $this->organizationId, $name],
        );
    }

    private function migrate(string $direction, LoggerInterface $logger = new NullLogger()): void
    {
        require_once \dirname(__DIR__, 4) . '/migrations/2026/Version20261229110000.php';

        $this->apply(new Version20261229110000($this->owner, $logger), $direction);
    }

    private function apply(AbstractMigration $migration, string $direction): void
    {
        'up' === $direction ? $migration->up(new Schema()) : $migration->down(new Schema());

        foreach ($migration->getSql() as $query) {
            $this->owner->executeStatement($query->getStatement());
        }
    }
}
