<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Organization\Membership\Application;

use Erpify\Organization\Membership\Application\OrganizationAdministrators;
use Erpify\Organization\Membership\Domain\MembershipStanding;
use Erpify\Organization\Organization\Domain\Entity\Organization;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Unit\Organization\Organization\Application\InMemoryOrganizationRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(OrganizationAdministrators::class)]
#[CoversClass(MembershipStanding::class)]
final class OrganizationAdministratorsTest extends TestCase
{
    private const string FIRST = '0190f500-0000-7000-8000-0000000000c1';

    private const string SECOND = '0190f500-0000-7000-8000-0000000000c2';

    private const string SUSPENDED = '0190f500-0000-7000-8000-0000000000c3';

    private const string OF_ANOTHER = '0190f500-0000-7000-8000-0000000000c4';

    private const string VIEWER = '0190f500-0000-7000-8000-0000000000c5';

    #[Test]
    public function onlyWhoMayWorkHereAndHoldsAdminHereAdministersIt(): void
    {
        $this->assertSame([self::FIRST, self::SECOND], $this->administrators()->ids());
    }

    #[Test]
    public function theLockIsTheOrganizationsInContext(): void
    {
        $organizations = new InMemoryOrganizationRepository();
        $organizations->save(Organization::provision(FixedTenantContext::ORGANIZATION_ID, 'ACME'));

        $this->administrators($organizations)->hold();

        $this->assertSame([FixedTenantContext::ORGANIZATION_ID], $organizations->held);
    }

    #[Test]
    public function whoHoldsAdminInAnyOrganizationIsFoundSuspendedOrNot(): void
    {
        $administrators = $this->administrators();

        $this->assertTrue($administrators->includeAnywhere(self::FIRST));
        $this->assertTrue($administrators->includeAnywhere(self::OF_ANOTHER));
        $this->assertTrue($administrators->includeAnywhere(self::SUSPENDED));
        $this->assertFalse($administrators->includeAnywhere(self::VIEWER));
    }

    private function administrators(
        InMemoryOrganizationRepository $organizations = new InMemoryOrganizationRepository(),
    ): OrganizationAdministrators {
        $memberships = new InMemoryMembershipRepository();
        $memberships->join(self::SECOND, FixedTenantContext::ORGANIZATION_ID, Role::VIEWER, Role::ADMIN);
        $memberships->join(self::FIRST, FixedTenantContext::ORGANIZATION_ID, Role::ADMIN);
        $memberships->join(self::VIEWER, FixedTenantContext::ORGANIZATION_ID, Role::VIEWER);
        $memberships->join(self::OF_ANOTHER, FixedTenantContext::ORGANIZATION_ID, Role::VIEWER);
        $memberships->join(self::OF_ANOTHER, FixedTenantContext::OTHER_ORGANIZATION_ID, Role::ADMIN);
        $memberships->join(self::SUSPENDED, FixedTenantContext::ORGANIZATION_ID, Role::ADMIN)->suspend();

        return new OrganizationAdministrators($memberships, $organizations, new FixedTenantContext());
    }
}
