<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Organization\Membership\Application;

use Erpify\Organization\Membership\Application\OrganizationMembers;
use Erpify\Organization\Membership\Domain\Entity\Membership;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(OrganizationMembers::class)]
final class OrganizationMembersTest extends TestCase
{
    private const string FIRST = '0190f500-0000-7000-8000-0000000000c1';

    private const string SECOND = '0190f500-0000-7000-8000-0000000000c2';

    private const string OF_ANOTHER = '0190f500-0000-7000-8000-0000000000c3';

    #[Test]
    public function itAnswersForTheOrganizationInContextAndNoOther(): void
    {
        $memberships = new InMemoryMembershipRepository();
        $memberships->save(Membership::grant(Uuid::generate(), self::SECOND, FixedTenantContext::ORGANIZATION_ID));
        $memberships->save(Membership::grant(Uuid::generate(), self::FIRST, FixedTenantContext::ORGANIZATION_ID));
        $memberships->save(
            Membership::grant(Uuid::generate(), self::OF_ANOTHER, FixedTenantContext::OTHER_ORGANIZATION_ID),
        );
        $memberships->save(
            Membership::grant(Uuid::generate(), self::FIRST, FixedTenantContext::OTHER_ORGANIZATION_ID),
        );
        $members = new OrganizationMembers($memberships, new FixedTenantContext());

        $this->assertTrue($members->include(self::FIRST), 'a member of two organizations');
        $this->assertFalse($members->include(self::OF_ANOTHER), 'a member of another organization');
        $this->assertFalse($members->include(Uuid::generate()), 'a member of none');
    }

    #[Test]
    public function itTellsWhetherAPersonBelongsToAnotherOrganization(): void
    {
        $memberships = new InMemoryMembershipRepository();
        $memberships->join(self::SECOND, FixedTenantContext::ORGANIZATION_ID);
        $memberships->join(self::FIRST, FixedTenantContext::ORGANIZATION_ID);
        $memberships->join(self::FIRST, FixedTenantContext::OTHER_ORGANIZATION_ID);
        $memberships->join(self::OF_ANOTHER, FixedTenantContext::OTHER_ORGANIZATION_ID);

        $members = new OrganizationMembers($memberships, new FixedTenantContext());

        $this->assertTrue($members->belongsElsewhere(self::FIRST), 'here and elsewhere');
        $this->assertTrue($members->belongsElsewhere(self::OF_ANOTHER), 'elsewhere alone');
        $this->assertFalse($members->belongsElsewhere(self::SECOND), 'here alone');
        $this->assertFalse($members->belongsElsewhere(Uuid::generate()), 'nowhere');
    }
}
