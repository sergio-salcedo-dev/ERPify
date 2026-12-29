<?php

declare(strict_types=1);

namespace Erpify\Organization\Membership\Domain\Event;

use Override;

/**
 * Records that an organization lifted the suspension of a person.
 */
final class MembershipReinstated extends MembershipEvent
{
    #[Override]
    public static function eventName(): string
    {
        return 'erpify.organization.membership.reinstated';
    }
}
