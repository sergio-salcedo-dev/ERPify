<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Infrastructure\Security;

use Erpify\Iam\Identity\Infrastructure\Security\ActiveMembership;
use Erpify\Organization\Membership\Domain\Enum\MembershipStatus;
use Erpify\Organization\Membership\Domain\MembershipStanding;
use Erpify\Shared\Access\Domain\Role;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Whose roles these are. Every answer but the one about the person admitted is none, because this is what the
 * permission voter decides from.
 *
 * @internal
 */
#[CoversClass(ActiveMembership::class)]
final class ActiveMembershipTest extends TestCase
{
    private const string PERSON = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a01';

    private const string SOMEBODY_ELSE = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a02';

    #[Test]
    public function thePersonAdmittedHoldsTheRolesOfTheirMembership(): void
    {
        $membership = ActiveMemberships::of(self::PERSON, Role::ADMIN, Role::AUDIT_READER);

        $this->assertSame(['ADMIN', 'AUDIT_READER'], $membership->rolesOf(self::PERSON));
        $this->assertSame(['ADMIN', 'AUDIT_READER'], $membership->rolesOf(\strtoupper(self::PERSON)));
    }

    #[Test]
    public function nobodyElseHoldsThem(): void
    {
        $membership = ActiveMemberships::of(self::PERSON, Role::ADMIN);

        $this->assertSame([], $membership->rolesOf(self::SOMEBODY_ELSE));
        $this->assertSame([], $membership->rolesOf(null));
    }

    #[Test]
    public function aSuspendedMembershipCarriesNoRole(): void
    {
        $suspended = new MembershipStanding(MembershipStatus::SUSPENDED, [Role::ADMIN]);

        $this->assertSame([], ActiveMemberships::bound(self::PERSON, $suspended)->rolesOf(self::PERSON));
    }

    #[Test]
    public function withoutARequestOrWithNothingBoundToItThereIsNoRole(): void
    {
        $this->assertSame([], ActiveMemberships::ofNobody()->rolesOf(self::PERSON));

        $requests = new RequestStack([new Request()]);

        $this->assertSame([], (new ActiveMembership($requests))->rolesOf(self::PERSON));
    }

    /**
     * The service outlives the request in worker mode, so what one request bound must be unreadable in the next.
     */
    #[Test]
    public function nothingIsCarriedIntoTheNextRequest(): void
    {
        $first = new Request();
        $standing = new MembershipStanding(MembershipStatus::ACTIVE, [Role::ADMIN]);
        ActiveMembership::bind($first, self::PERSON, $standing, false);
        $requests = new RequestStack([$first]);
        $membership = new ActiveMembership($requests);

        $this->assertSame(['ADMIN'], $membership->rolesOf(self::PERSON));

        $requests->pop();
        $requests->push(new Request());
        $this->assertSame([], $membership->rolesOf(self::PERSON));
    }
}
