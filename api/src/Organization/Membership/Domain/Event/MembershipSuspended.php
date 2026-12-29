<?php

declare(strict_types=1);

namespace Erpify\Organization\Membership\Domain\Event;

use Override;

/**
 * Records that an organization suspended a person: they may not work there until it lifts the suspension.
 */
final class MembershipSuspended extends MembershipEvent
{
    #[Override]
    public static function eventName(): string
    {
        return 'erpify.organization.membership.suspended';
    }
}
