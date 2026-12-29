<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Organization\Membership\Application;

use Erpify\Organization\Membership\Application\GrantMembership;
use Erpify\Organization\Membership\Domain\Exception\OrganizationNotProvisioned;
use Erpify\Organization\Membership\Domain\Exception\UserAlreadyMember;
use Erpify\Organization\Organization\Domain\Entity\Organization;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Uuid\Domain\InvalidUuidException;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Unit\Organization\Organization\Application\InMemoryOrganizationRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(GrantMembership::class)]
#[CoversClass(OrganizationNotProvisioned::class)]
#[CoversClass(UserAlreadyMember::class)]
final class GrantMembershipTest extends TestCase
{
    public function testGrantsMembershipInTheProvisionedOrganization(): void
    {
        $organization = Organization::provision(Uuid::generate(), 'ACME Corp');
        $organizations = new InMemoryOrganizationRepository();
        $organizations->save($organization);

        $memberships = new InMemoryMembershipRepository();
        $userId = Uuid::generate();

        $membership = (new GrantMembership($memberships, $organizations))->grant($userId, Role::ADMIN);

        $this->assertSame([$membership], $memberships->saved);
        $this->assertSame($userId, $membership->userId());
        $this->assertSame($organization->getId(), $membership->organizationId());
        $this->assertSame([Role::ADMIN], $membership->standing()->roles);
        $this->assertTrue($membership->standing()->isActive());
    }

    public function testRejectsWhenNoOrganizationIsProvisioned(): void
    {
        $granter = new GrantMembership(new InMemoryMembershipRepository(), new InMemoryOrganizationRepository());

        $this->expectException(OrganizationNotProvisioned::class);

        $granter->grant(Uuid::generate());
    }

    public function testRejectsAMalformedUserIdBeforeTouchingTheRepositories(): void
    {
        // Empty org repo: an unguarded id would surface OrganizationNotProvisioned (or a raw DBAL error at
        // the lookup); InvalidUuidException winning proves the id is validated at ingress, before any lookup.
        $granter = new GrantMembership(new InMemoryMembershipRepository(), new InMemoryOrganizationRepository());

        $this->expectException(InvalidUuidException::class);

        $granter->grant('not-a-uuid');
    }

    public function testRejectsASecondMembershipForTheSameUser(): void
    {
        $memberships = new InMemoryMembershipRepository();
        $granter = new GrantMembership($memberships, $this->organizationsWith('ACME Corp'));
        $userId = Uuid::generate();
        $granter->grant($userId);

        $this->expectException(UserAlreadyMember::class);

        $granter->grant($userId);
    }

    /**
     * The bootstrap has no organization to name and an invitation always has one, so the second never falls back on
     * the first's answer.
     */
    public function testGrantsMembershipInTheOrganizationNamed(): void
    {
        $memberships = new InMemoryMembershipRepository();
        $granter = new GrantMembership($memberships, $this->organizationsWith('ACME Corp'));

        $membership = $granter->grantIn(FixedTenantContext::OTHER_ORGANIZATION_ID, Uuid::generate(), Role::EDITOR);

        $this->assertSame([$membership], $memberships->saved);
        $this->assertSame(FixedTenantContext::OTHER_ORGANIZATION_ID, $membership->organizationId());
        $this->assertSame([Role::EDITOR], $membership->standing()->roles);
    }

    public function testSomebodyMayBelongToSeveralOrganizationsAndHoldOtherRolesInEach(): void
    {
        $memberships = new InMemoryMembershipRepository();
        $granter = new GrantMembership($memberships, $this->organizationsWith('ACME Corp'));
        $userId = Uuid::generate();

        $granter->grantIn(FixedTenantContext::OTHER_ORGANIZATION_ID, $userId, Role::ADMIN);
        $granter->grantIn(FixedTenantContext::ORGANIZATION_ID, $userId, Role::VIEWER);

        $standings = $memberships->standingsOf($userId);
        $this->assertSame([Role::ADMIN], ($standings[FixedTenantContext::OTHER_ORGANIZATION_ID] ?? null)?->roles);
        $this->assertSame([Role::VIEWER], ($standings[FixedTenantContext::ORGANIZATION_ID] ?? null)?->roles);
    }

    private function organizationsWith(string $name): InMemoryOrganizationRepository
    {
        $organizations = new InMemoryOrganizationRepository();
        $organizations->save(Organization::provision(Uuid::generate(), $name));

        return $organizations;
    }
}
