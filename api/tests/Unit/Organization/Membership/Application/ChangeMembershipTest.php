<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Organization\Membership\Application;

use Erpify\Organization\Membership\Application\ChangeMembership;
use Erpify\Organization\Membership\Domain\Event\MembershipReinstated;
use Erpify\Organization\Membership\Domain\Event\MembershipRolesChanged;
use Erpify\Organization\Membership\Domain\Event\MembershipSuspended;
use Erpify\Organization\Membership\Domain\Exception\NotAMember;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Unit\Iam\Identity\Application\RecordingEventBus;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The three things an organization may do to one of its members, each on the membership of the organization in context
 * and on no other.
 *
 * @internal
 */
#[CoversClass(ChangeMembership::class)]
#[CoversClass(NotAMember::class)]
final class ChangeMembershipTest extends TestCase
{
    private const string PERSON = '0190f500-0000-7000-8000-0000000000c1';

    private InMemoryMembershipRepository $memberships;

    private RecordingEventBus $eventBus;

    private ChangeMembership $changeMembership;

    #[Override]
    protected function setUp(): void
    {
        $this->memberships = new InMemoryMembershipRepository();
        $this->eventBus = new RecordingEventBus();
        $this->changeMembership = new ChangeMembership($this->memberships, $this->eventBus, new FixedTenantContext());
    }

    #[Test]
    public function itChangesTheMembershipOfThisOrganizationAndLeavesTheOther(): void
    {
        $here = $this->memberships->join(self::PERSON, FixedTenantContext::ORGANIZATION_ID, Role::VIEWER);
        $there = $this->memberships->join(self::PERSON, FixedTenantContext::OTHER_ORGANIZATION_ID, Role::VIEWER);

        $this->changeMembership->assignRoles(self::PERSON, Role::ADMIN);
        $this->changeMembership->suspend(self::PERSON);

        $this->assertSame([Role::ADMIN], $here->standing()->roles);
        $this->assertFalse($here->standing()->isActive());
        $this->assertSame([Role::VIEWER], $there->standing()->roles);
        $this->assertTrue($there->standing()->isActive());
        $this->assertSame(2, $this->memberships->saves);
        $this->assertSame(
            [MembershipRolesChanged::class, MembershipSuspended::class],
            \array_map(\get_class(...), $this->eventBus->publishedEvents),
        );
    }

    #[Test]
    public function itLiftsASuspension(): void
    {
        $membership = $this->memberships->join(self::PERSON, FixedTenantContext::ORGANIZATION_ID, Role::VIEWER);
        $this->changeMembership->suspend(self::PERSON);

        $this->changeMembership->reinstate(self::PERSON);

        $this->assertTrue($membership->standing()->isActive());
        $this->assertInstanceOf(MembershipReinstated::class, \array_last($this->eventBus->publishedEvents));
    }

    #[Test]
    public function aMemberOfAnotherOrganizationAloneIsNotAMemberHere(): void
    {
        $this->memberships->join(self::PERSON, FixedTenantContext::OTHER_ORGANIZATION_ID, Role::ADMIN);

        $this->assertNull($this->changeMembership->standingForUpdate(self::PERSON));

        try {
            $this->changeMembership->suspend(self::PERSON);
            $this->fail('Somebody who is not a member was suspended.');
        } catch (NotAMember $notAMember) {
            $this->assertSame('not-a-member', $notAMember->type());
            $this->assertSame(0, $this->memberships->saves);
            $this->assertSame([], $this->eventBus->publishedEvents);
        }
    }

    #[Test]
    public function itAnswersWhatAPersonIsHere(): void
    {
        $this->memberships->join(self::PERSON, FixedTenantContext::ORGANIZATION_ID, Role::EDITOR);

        $this->assertSame([Role::EDITOR], $this->changeMembership->standingForUpdate(self::PERSON)?->roles);
        $this->assertNull($this->changeMembership->standingForUpdate(Uuid::generate()));
    }
}
