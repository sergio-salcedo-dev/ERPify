<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Organization\Membership\Domain\Event;

use DateTimeImmutable;
use Erpify\Organization\Membership\Domain\Event\MembershipEvent;
use Erpify\Organization\Membership\Domain\Event\MembershipReinstated;
use Erpify\Organization\Membership\Domain\Event\MembershipRolesChanged;
use Erpify\Organization\Membership\Domain\Event\MembershipSuspended;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Event\Domain\DomainEvent;
use Erpify\Shared\Event\Domain\Exception\CorruptEventStoreRow;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ValueError;

/**
 * What is stored about a membership and what is read back from it.
 *
 * @internal
 */
#[CoversClass(MembershipEvent::class)]
#[CoversClass(MembershipReinstated::class)]
#[CoversClass(MembershipSuspended::class)]
#[CoversClass(MembershipRolesChanged::class)]
final class MembershipEventTest extends TestCase
{
    private const string MEMBERSHIP_ID = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a80';

    private const string USER_ID = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a82';

    private const string EVENT_ID = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a81';

    private const string OCCURRED_ON = '2026-07-19T09:45:00+00:00';

    /**
     * @param class-string<MembershipEvent> $class
     */
    #[Test]
    #[DataProvider('provideAChangeOfStandingNamesTheMembershipAndThePersonCases')]
    public function aChangeOfStandingNamesTheMembershipAndThePerson(string $class, string $name): void
    {
        $event = new $class(
            self::MEMBERSHIP_ID,
            self::USER_ID,
            self::EVENT_ID,
            new DateTimeImmutable(self::OCCURRED_ON),
        );
        $read = $class::fromPrimitives(
            self::MEMBERSHIP_ID,
            $event->toPrimitives(),
            self::EVENT_ID,
            self::OCCURRED_ON,
        );

        $this->assertSame($name, $class::eventName());
        $this->assertSame('Organization.Membership', $class::aggregateType());
        $this->assertSame(['userId' => self::USER_ID], $event->toPrimitives());
        $this->assertSame(self::facts($event), self::facts($read));
    }

    /**
     * @return iterable<string, array{class-string<MembershipEvent>, string}>
     */
    public static function provideAChangeOfStandingNamesTheMembershipAndThePersonCases(): iterable
    {
        yield 'suspended' => [MembershipSuspended::class, 'erpify.organization.membership.suspended'];
        yield 'reinstated' => [MembershipReinstated::class, 'erpify.organization.membership.reinstated'];
    }

    #[Test]
    public function aChangeOfRolesCarriesTheWholeResultingSet(): void
    {
        $event = new MembershipRolesChanged(
            self::MEMBERSHIP_ID,
            self::USER_ID,
            [Role::EDITOR, Role::AUDIT_READER],
            self::EVENT_ID,
            new DateTimeImmutable(self::OCCURRED_ON),
        );
        $stored = ['userId' => self::USER_ID, 'roles' => ['EDITOR', 'AUDIT_READER']];

        $this->assertSame('erpify.organization.membership.roles-changed', $event::eventName());
        $this->assertSame('Organization.Membership', $event::aggregateType());
        $this->assertSame($stored, $event->toPrimitives());
        $this->assertSame(self::facts($event), self::facts($this->rolesChangedFrom($stored)));
    }

    #[Test]
    public function aStoredRoleThatIsNotAStringIsRefused(): void
    {
        $this->expectException(CorruptEventStoreRow::class);

        $this->rolesChangedFrom(['userId' => self::USER_ID, 'roles' => [7]]);
    }

    #[Test]
    public function aStoredRoleTheCodeDoesNotKnowIsRefusedAndNotSkipped(): void
    {
        $this->expectException(ValueError::class);

        $this->rolesChangedFrom(['userId' => self::USER_ID, 'roles' => ['EDITOR', 'GHOST_ROLE']]);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function rolesChangedFrom(array $body): MembershipRolesChanged
    {
        return MembershipRolesChanged::fromPrimitives(
            self::MEMBERSHIP_ID,
            $body,
            self::EVENT_ID,
            self::OCCURRED_ON,
        );
    }

    /** @return list<mixed> */
    private static function facts(DomainEvent $event): array
    {
        return [
            $event::class,
            $event->aggregateId(),
            $event->eventId(),
            $event->occurredOn()->getTimestamp(),
            $event->toPrimitives(),
        ];
    }
}
