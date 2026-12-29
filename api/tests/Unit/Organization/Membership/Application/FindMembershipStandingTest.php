<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Organization\Membership\Application;

use Erpify\Organization\Membership\Application\FindMembershipStanding;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Uuid\Domain\InvalidUuidException;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(FindMembershipStanding::class)]
final class FindMembershipStandingTest extends TestCase
{
    private const string PERSON = '0190f500-0000-7000-8000-0000000000c1';

    #[Test]
    public function itAnswersForTheOrganizationNamedAndNoOther(): void
    {
        $memberships = new InMemoryMembershipRepository();
        $memberships->join(self::PERSON, FixedTenantContext::ORGANIZATION_ID, Role::ADMIN);
        $standings = new FindMembershipStanding($memberships);

        $this->assertSame([Role::ADMIN], $standings->in(FixedTenantContext::ORGANIZATION_ID, self::PERSON)?->roles);
        $this->assertSame(
            [Role::ADMIN],
            $standings->in(\strtoupper(FixedTenantContext::ORGANIZATION_ID), \strtoupper(self::PERSON))?->roles,
        );
        $this->assertNull($standings->in(FixedTenantContext::OTHER_ORGANIZATION_ID, self::PERSON));
    }

    #[Test]
    public function itListsEveryOrganizationOfThePerson(): void
    {
        $memberships = new InMemoryMembershipRepository();
        $memberships->join(self::PERSON, FixedTenantContext::ORGANIZATION_ID, Role::ADMIN);
        $memberships->join(self::PERSON, FixedTenantContext::OTHER_ORGANIZATION_ID, Role::VIEWER)->suspend();

        $standings = (new FindMembershipStanding($memberships))->allOf(self::PERSON);

        $this->assertEqualsCanonicalizing(
            [FixedTenantContext::ORGANIZATION_ID, FixedTenantContext::OTHER_ORGANIZATION_ID],
            \array_keys($standings),
        );
        $this->assertTrue(($standings[FixedTenantContext::ORGANIZATION_ID] ?? null)?->isActive());
        $this->assertFalse(($standings[FixedTenantContext::OTHER_ORGANIZATION_ID] ?? null)?->isActive());
    }

    #[Test]
    public function aMalformedOrganizationIsRefusedBeforeAnyRead(): void
    {
        $this->expectException(InvalidUuidException::class);

        (new FindMembershipStanding(new InMemoryMembershipRepository()))->in('not-a-uuid', self::PERSON);
    }

    #[Test]
    public function aMalformedPersonIsRefusedBeforeAnyRead(): void
    {
        $this->expectException(InvalidUuidException::class);

        (new FindMembershipStanding(new InMemoryMembershipRepository()))->allOf('not-a-uuid');
    }
}
