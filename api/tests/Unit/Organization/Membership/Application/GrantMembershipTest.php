<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Organization\Membership\Application;

use Erpify\Organization\Membership\Application\GrantMembership;
use Erpify\Organization\Membership\Domain\Exception\UserAlreadyMember;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Uuid\Domain\InvalidUuidException;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(GrantMembership::class)]
#[CoversClass(UserAlreadyMember::class)]
final class GrantMembershipTest extends TestCase
{
    public function testRejectsAMalformedUserIdBeforeTouchingTheRepositories(): void
    {
        $granter = new GrantMembership(new InMemoryMembershipRepository());

        $this->expectException(InvalidUuidException::class);

        $granter->grantIn(FixedTenantContext::ORGANIZATION_ID, 'not-a-uuid');
    }

    public function testRejectsASecondMembershipForTheSameUser(): void
    {
        $memberships = new InMemoryMembershipRepository();
        $granter = new GrantMembership($memberships);
        $userId = Uuid::generate();
        $granter->grantIn(FixedTenantContext::ORGANIZATION_ID, $userId);

        $this->expectException(UserAlreadyMember::class);

        $granter->grantIn(FixedTenantContext::ORGANIZATION_ID, $userId);
    }

    public function testGrantsMembershipInTheOrganizationNamed(): void
    {
        $memberships = new InMemoryMembershipRepository();
        $granter = new GrantMembership($memberships);

        $membership = $granter->grantIn(FixedTenantContext::OTHER_ORGANIZATION_ID, Uuid::generate(), Role::EDITOR);

        $this->assertSame([$membership], $memberships->saved);
        $this->assertSame(FixedTenantContext::OTHER_ORGANIZATION_ID, $membership->organizationId());
        $this->assertSame([Role::EDITOR], $membership->standing()->roles);
        $this->assertTrue($membership->standing()->isActive());
        $this->assertSame([Role::EDITOR], $membership->standing()->roles);
    }

    public function testSomebodyMayBelongToSeveralOrganizationsAndHoldOtherRolesInEach(): void
    {
        $memberships = new InMemoryMembershipRepository();
        $granter = new GrantMembership($memberships);
        $userId = Uuid::generate();

        $granter->grantIn(FixedTenantContext::OTHER_ORGANIZATION_ID, $userId, Role::ADMIN);
        $granter->grantIn(FixedTenantContext::ORGANIZATION_ID, $userId, Role::VIEWER);

        $standings = $memberships->standingsOf($userId);
        $this->assertSame([Role::ADMIN], ($standings[FixedTenantContext::OTHER_ORGANIZATION_ID] ?? null)?->roles);
        $this->assertSame([Role::VIEWER], ($standings[FixedTenantContext::ORGANIZATION_ID] ?? null)?->roles);
    }
}
