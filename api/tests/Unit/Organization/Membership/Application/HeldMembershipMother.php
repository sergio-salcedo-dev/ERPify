<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Organization\Membership\Application;

use Erpify\Organization\Membership\Application\HeldMembership;
use Erpify\Organization\Membership\Domain\Enum\MembershipStatus;
use Erpify\Shared\Uuid\Domain\Uuid;

/**
 * @internal
 */
final class HeldMembershipMother
{
    public static function activeIn(string $organizationId, ?string $id = null, string $name = 'ACME'): HeldMembership
    {
        return new HeldMembership($id ?? Uuid::generate(), $organizationId, $name, MembershipStatus::ACTIVE);
    }

    public static function suspendedIn(string $organizationId, ?string $id = null): HeldMembership
    {
        return new HeldMembership($id ?? Uuid::generate(), $organizationId, 'ACME', MembershipStatus::SUSPENDED);
    }
}
