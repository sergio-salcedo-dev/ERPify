<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Organization\Membership\Domain\Entity;

use Erpify\Organization\Membership\Domain\Entity\Membership;
use Erpify\Organization\Membership\Domain\Enum\MembershipStatus;
use Erpify\Organization\Membership\Domain\Event\MembershipReinstated;
use Erpify\Organization\Membership\Domain\Event\MembershipRolesChanged;
use Erpify\Organization\Membership\Domain\Event\MembershipSuspended;
use Erpify\Organization\Membership\Domain\Exception\InvalidMembershipTransition;
use Erpify\Organization\Membership\Domain\MembershipStanding;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Event\Domain\OrganizationDomainEvent;
use Erpify\Shared\Uuid\Domain\InvalidUuidException;
use Erpify\Shared\Uuid\Domain\Uuid;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(Membership::class)]
#[CoversClass(InvalidMembershipTransition::class)]
#[CoversClass(MembershipRolesChanged::class)]
#[CoversClass(MembershipStanding::class)]
#[CoversClass(MembershipSuspended::class)]
#[CoversClass(MembershipReinstated::class)]
final class MembershipTest extends TestCase
{
    public function testGrantBindsTheUserToTheOrganization(): void
    {
        $id = Uuid::generate();
        $userId = Uuid::generate();
        $organizationId = Uuid::generate();

        $membership = Membership::grant($id, $userId, $organizationId);

        $this->assertSame($id, $membership->getId());
        $this->assertSame($userId, $membership->userId());
        $this->assertSame($organizationId, $membership->organizationId());
    }

    public function testGrantRejectsAMalformedUserId(): void
    {
        $this->expectException(InvalidUuidException::class);

        Membership::grant(Uuid::generate(), 'not-a-uuid', Uuid::generate());
    }

    public function testGrantRejectsAMalformedOrganizationId(): void
    {
        $this->expectException(InvalidUuidException::class);

        Membership::grant(Uuid::generate(), Uuid::generate(), 'not-a-uuid');
    }

    public function testGrantOpensAnActiveMembershipWithTheRolesGivenAndNoneTwice(): void
    {
        $membership = $this->granted(Role::ADMIN, Role::VIEWER, Role::ADMIN);

        $this->assertSame(MembershipStatus::ACTIVE, $membership->standing()->status);
        $this->assertSame([Role::ADMIN, Role::VIEWER], $membership->standing()->roles);
        $this->assertSame([], $membership->pullDomainEvents(), 'the grant is told by whoever made it');
    }

    public function testChangingTheRolesReplacesTheWholeSetAndSaysSoForItsOrganization(): void
    {
        $membership = $this->granted(Role::ADMIN);

        $membership->changeRoles(Role::EDITOR, Role::AUDIT_READER, Role::EDITOR);

        $this->assertSame([Role::EDITOR, Role::AUDIT_READER], $membership->standing()->roles);

        $event = $this->onlyEventOf($membership);
        $this->assertInstanceOf(MembershipRolesChanged::class, $event);
        $this->assertSame(
            ['userId' => $membership->userId(), 'roles' => ['EDITOR', 'AUDIT_READER']],
            $event->toPrimitives(),
        );
    }

    /**
     * The roles outlive a suspension, so lifting it gives back what the person had and nobody has to remember it.
     */
    public function testASuspensionKeepsTheRolesAndIsLifted(): void
    {
        $membership = $this->granted(Role::ADMIN);

        $membership->suspend();

        $this->assertFalse($membership->standing()->isActive());
        $this->assertFalse($membership->standing()->administers());
        $this->assertTrue($membership->standing()->holdsAdministration());
        $this->assertInstanceOf(MembershipSuspended::class, $this->onlyEventOf($membership));

        $membership->reinstate();

        $this->assertTrue($membership->standing()->administers());
        $this->assertInstanceOf(MembershipReinstated::class, $this->onlyEventOf($membership));
    }

    public function testItIsNeitherSuspendedNorReinstatedTwice(): void
    {
        $membership = $this->granted();

        try {
            $membership->reinstate();
            $this->fail('An active membership was reinstated.');
        } catch (InvalidMembershipTransition $invalidMembershipTransition) {
            $this->assertSame('invalid-membership-transition', $invalidMembershipTransition->type());
        }

        $membership->suspend();
        $membership->pullDomainEvents();

        try {
            $membership->suspend();
            $this->fail('A suspended membership was suspended.');
        } catch (InvalidMembershipTransition) {
            $this->assertSame([], $membership->pullDomainEvents());
        }
    }

    private function granted(Role ...$roles): Membership
    {
        return Membership::grant(Uuid::generate(), Uuid::generate(), Uuid::generate(), ...$roles);
    }

    private function onlyEventOf(Membership $membership): OrganizationDomainEvent
    {
        $events = $membership->pullDomainEvents();

        $this->assertCount(1, $events);
        $this->assertInstanceOf(OrganizationDomainEvent::class, $events[0]);
        $this->assertSame($membership->getId(), $events[0]->aggregateId());
        $this->assertSame($membership->organizationId(), $events[0]->organizationId());

        return $events[0];
    }
}
