<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Organization\Membership;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Erpify\Organization\Membership\Application\StoredMembershipRolesUnreadable;
use Erpify\Organization\Membership\Infrastructure\Persistence\Doctrine\DbalStoredMembershipRoles;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The probes of the stored roles, over the connection the application gives them and rows of two organizations with
 * nobody in context. Every shape here is one the aggregate refuses to build, so a test over hydrated objects would be
 * about states that never reach the reads.
 *
 * The rows are committed, because the probes read on a session of their own. The table is emptied before and after.
 *
 * @internal
 */
#[CoversClass(DbalStoredMembershipRoles::class)]
#[CoversClass(StoredMembershipRolesUnreadable::class)]
final class DbalStoredMembershipRolesTest extends KernelTestCase
{
    use ResolvesContainerServices;
    use SeatsAnOrganization;

    private Connection $owner;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->owner = OwnerConnection::beside($this->service(Connection::class));
        $this->owner->executeStatement('TRUNCATE membership');
    }

    protected function tearDown(): void
    {
        $this->owner->executeStatement('TRUNCATE membership');
        parent::tearDown();
    }

    #[Test]
    public function itFindsNothingInWhatTheApplicationWrites(): void
    {
        $this->store('[]');
        $this->store((string) \json_encode(\array_column(Role::cases(), 'value')));

        $this->assertSame([], $this->probe()->valuesOutsideTheEnum());
        $this->assertSame(0, $this->probe()->malformed());
    }

    /**
     * A JSON `null` expands to SQL NULL, for which `NOT IN` is never true, so it needs an arm of its own.
     */
    #[Test]
    public function itReportsEachValueNoRoleBacksInWhicheverOrganizationItIs(): void
    {
        $this->store('["MANAGER", "GHOST"]');
        $this->store('["ADMIN", null, "GHOST"]', FixedTenantContext::OTHER_ORGANIZATION_ID);

        $this->assertSame(['GHOST', 'null'], $this->probe()->valuesOutsideTheEnum());
    }

    /**
     * Expanding what is not an array raises, and one such row would take the answer about every other one with it.
     */
    #[Test]
    public function aColumnThatIsNoArrayIsCountedAndDoesNotHideTheRest(): void
    {
        $this->store('{"a": "ADMIN"}', FixedTenantContext::OTHER_ORGANIZATION_ID);
        $this->store('["GHOST"]');

        $this->assertSame(1, $this->probe()->malformed());
        $this->assertSame(['GHOST'], $this->probe()->valuesOutsideTheEnum());
    }

    #[Test]
    public function aDatabaseThatDoesNotAnswerIsNoVerdict(): void
    {
        $probe = new DbalStoredMembershipRoles(DriverManager::getConnection(
            ['driver' => 'pdo_pgsql', 'host' => '127.0.0.1', 'port' => 1, 'dbname' => 'nowhere'],
        ));

        try {
            $probe->valuesOutsideTheEnum();
            $this->fail('A read that failed was taken for a clean one.');
        } catch (StoredMembershipRolesUnreadable) {
            $this->expectException(StoredMembershipRolesUnreadable::class);
            $probe->malformed();
        }
    }

    private function store(string $roles, string $organizationId = FixedTenantContext::ORGANIZATION_ID): void
    {
        $this->seatOrganization($organizationId);
        $this->owner->executeStatement(
            'INSERT INTO membership (id, user_id, organization_id, roles, status, created_at, updated_at) '
            . "VALUES (?, ?, ?, ?, 'ACTIVE', now(), now())",
            [Uuid::generate(), Uuid::generate(), $organizationId, $roles],
        );
    }

    private function probe(): DbalStoredMembershipRoles
    {
        return $this->service(DbalStoredMembershipRoles::class);
    }
}
