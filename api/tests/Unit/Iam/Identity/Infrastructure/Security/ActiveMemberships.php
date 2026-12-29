<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Infrastructure\Security;

use Erpify\Iam\Identity\Infrastructure\Security\ActiveMembership;
use Erpify\Organization\Membership\Domain\Enum\MembershipStatus;
use Erpify\Organization\Membership\Domain\MembershipStanding;
use Erpify\Shared\Access\Domain\Role;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The real {@see ActiveMembership}, as a request admitted for that person leaves it.
 *
 * @internal
 */
final readonly class ActiveMemberships
{
    public static function of(string $userId, Role ...$roles): ActiveMembership
    {
        return self::bound($userId, new MembershipStanding(MembershipStatus::ACTIVE, \array_values($roles)));
    }

    public static function bound(string $userId, MembershipStanding $standing): ActiveMembership
    {
        $request = new Request();
        ActiveMembership::bind($request, $userId, $standing, false);

        $requests = new RequestStack();
        $requests->push($request);

        return new ActiveMembership($requests);
    }

    public static function ofNobody(): ActiveMembership
    {
        return new ActiveMembership(new RequestStack());
    }
}
