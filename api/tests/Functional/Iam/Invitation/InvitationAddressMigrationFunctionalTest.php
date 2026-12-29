<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Invitation;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Exception\AbortMigration;
use DoctrineMigrations\Version20261229170000;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The migration that lets an invitation say whom it is for, over rows as each version writes them. Everything runs in
 * a transaction of the owner that is always rolled back, so the schema is left as it was found.
 *
 * @internal
 */
#[CoversNothing]
final class InvitationAddressMigrationFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;

    private Connection $owner;

    private string $organizationId;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->owner = OwnerConnection::openBeside($this->service(Connection::class));
        $this->owner->beginTransaction();
        $this->owner->executeStatement(
            'TRUNCATE organization, identity_user, membership, iam_invitation, iam_session CASCADE',
        );
        $this->organizationId = $this->organization();
    }

    protected function tearDown(): void
    {
        $this->owner->rollBack();
        $this->owner->close();
        parent::tearDown();
    }

    #[Test]
    public function aPendingInvitationTakesTheAddressAndTheRolesAndNobodyIsAMemberBeforeAccepting(): void
    {
        $this->migrate('down');
        $member = $this->person('member', 'ACTIVE');
        $this->membership($member, '["ADMIN"]');
        $this->invitation($member, 'ACCEPTED');
        $waiting = $this->person('waiting', 'INVITED');
        $this->membership($waiting, '["EDITOR"]');
        $this->invitation($waiting, 'SENT');
        $withdrawn = $this->person('withdrawn', 'REVOKED');
        $this->invitation($withdrawn, 'REVOKED');

        $this->migrate('up');

        $this->assertSame(
            [
                ['ACCEPTED', null, null, 'member'],
                ['REVOKED', null, null, 'withdrawn'],
                ['SENT', 'waiting', '["EDITOR"]', null],
            ],
            $this->invitations(),
        );
        $this->assertSame([$member], $this->owner->fetchFirstColumn('SELECT user_id FROM membership'));
        // What accepting activates, whose address it goes on being.
        $this->assertSame(
            'INVITED',
            $this->owner->fetchOne('SELECT status FROM identity_user WHERE id = ?', [$waiting]),
        );
        $this->assertSame(
            ['member' => 'ACTIVE', 'waiting' => 'INVITED'],
            $this->owner->fetchAllKeyValue('SELECT email, status FROM organization_people ORDER BY email'),
        );
    }

    /** One that could not be accepted, or that a newer one replaced, does not come back to life. */
    #[Test]
    public function onlyTheNewestOfThoseThatCouldBeAcceptedStaysPending(): void
    {
        $this->migrate('down');
        $twice = $this->person('twice', 'INVITED');
        $this->membership($twice, '["VIEWER"]');
        $this->invitation($twice, 'SENT', createdAt: '2026-01-01');
        $newest = $this->invitation($twice, 'SENT', createdAt: '2026-01-02');
        $this->invitation($this->person('active already', 'ACTIVE'), 'SENT');
        $this->invitation(Uuid::generate(), 'SENT');
        $known = $this->invitation($this->person('known', 'ACTIVE'), 'SENT', provisions: false);

        $this->migrate('up');

        $this->assertEqualsCanonicalizing(
            [$newest, $known],
            $this->owner->fetchFirstColumn("SELECT id FROM iam_invitation WHERE status = 'SENT'"),
        );
        // It kept no roles, so accepting it gives none.
        $this->assertSame('[]', $this->owner->fetchOne('SELECT roles FROM iam_invitation WHERE id = ?', [$known]));
        $this->assertSame(3, $this->owner->fetchOne("SELECT COUNT(*) FROM iam_invitation WHERE status = 'REVOKED'"));
    }

    #[Test]
    public function goingBackGivesEverybodyWaitingTheirMembershipAndItsRolesBack(): void
    {
        $this->migrate('down');
        $waiting = $this->person('waiting', 'INVITED');
        $this->membership($waiting, '["EDITOR"]');
        $this->invitation($waiting, 'SENT');
        $before = $this->everythingBefore();

        $this->migrate('up');
        $this->migrate('down');

        $this->assertSame($before, $this->everythingBefore());

        $this->migrate('up');
        $this->assertSame([['SENT', 'waiting', '["EDITOR"]', null]], $this->invitations());
    }

    /** The previous version finds whom an invitation is for by the identity that was created with it. */
    #[Test]
    public function itDoesNotGoBackWhileAnInvitationIsForNobodyYet(): void
    {
        $this->owner->executeStatement(
            'INSERT INTO iam_invitation (id, organization_id, invited_user_id, token_hash, expires_at, status, '
            . "address, roles, created_at, updated_at) VALUES (?, ?, ?, 'digest', now(), 'SENT', 'new', '[]', now(), "
            . 'now())',
            [Uuid::generate(), $this->organizationId, Uuid::generate()],
        );

        $this->assertRefuses('down', '1 pending invitation(s)');
    }

    #[Test]
    public function itDoesNotGoBackWithTwoOrganizations(): void
    {
        $this->organization();

        $this->assertRefuses('down', 'more than one organization');
    }

    #[Test]
    public function aRoleThePoliciesFilterMovesNothing(): void
    {
        foreach (['down', 'up'] as $direction) {
            $this->owner->executeStatement('SET LOCAL ROLE erpify_app');
            $this->assertRefuses($direction, 'BYPASSRLS');
            $this->owner->executeStatement('RESET ROLE');
        }
    }

    private function assertRefuses(string $direction, string $reason): void
    {
        try {
            $this->migrate($direction);
            $this->fail("Expected {$direction}() to be refused.");
        } catch (AbortMigration $abortMigration) {
            $this->assertStringContainsString($reason, $abortMigration->getMessage());
        }
    }

    /**
     * @return list<list<mixed>> each with the name of the person its id is of, when it is of one
     */
    private function invitations(): array
    {
        return $this->owner->fetchAllNumeric(
            'SELECT i.status, i.address, i.roles, u.email FROM iam_invitation i '
            . 'LEFT JOIN identity_user u ON u.id = i.invited_user_id ORDER BY i.status, i.address',
        );
    }

    /**
     * @return list<list<mixed>>
     */
    private function everythingBefore(): array
    {
        return $this->owner->fetchAllNumeric(
            'SELECT i.id, i.invited_user_id, i.status, i.provisions_identity, u.email, u.status, m.roles, m.status, '
            . 'p.status FROM iam_invitation i JOIN identity_user u ON u.id = i.invited_user_id '
            . 'JOIN membership m ON m.user_id = u.id JOIN organization_people p ON p.id = u.id',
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

    private function person(string $name, string $status): string
    {
        $id = Uuid::generate();
        $this->owner->executeStatement(
            'INSERT INTO identity_user (id, email, status, failed_attempts, created_at, updated_at) '
            . 'VALUES (?, ?, ?, 0, now(), now())',
            [$id, $name, $status],
        );

        return $id;
    }

    private function membership(string $userId, string $roles): void
    {
        $this->owner->executeStatement(
            'INSERT INTO membership (id, user_id, organization_id, roles, created_at, updated_at) '
            . 'VALUES (?, ?, ?, ?, now(), now())',
            [Uuid::generate(), $userId, $this->organizationId, $roles],
        );
    }

    /** @SuppressWarnings("PHPMD.BooleanArgumentFlag") the column the previous version writes */
    private function invitation(
        string $userId,
        string $status,
        bool $provisions = true,
        string $createdAt = '2026-01-01',
    ): string {
        $id = Uuid::generate();
        $this->owner->executeStatement(
            'INSERT INTO iam_invitation (id, organization_id, invited_user_id, token_hash, expires_at, status, '
            . "provisions_identity, created_at, updated_at) VALUES (?, ?, ?, 'digest', now(), ?, ?, ?, ?)",
            [$id, $this->organizationId, $userId, $status, $provisions ? 'true' : 'false', $createdAt, $createdAt],
        );

        return $id;
    }

    private function migrate(string $direction): void
    {
        require_once \dirname(__DIR__, 4) . '/migrations/2026/Version20261229170000.php';

        $migration = new Version20261229170000($this->owner, new NullLogger());
        'up' === $direction ? $migration->up(new Schema()) : $migration->down(new Schema());

        foreach ($migration->getSql() as $query) {
            $this->owner->executeStatement($query->getStatement());
        }
    }
}
