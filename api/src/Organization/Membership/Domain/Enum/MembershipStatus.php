<?php

declare(strict_types=1);

namespace Erpify\Organization\Membership\Domain\Enum;

/**
 * Whether the person may work in the organization of the membership. It says nothing about the account, which has a
 * status of its own: a suspension in one organization is not one in another.
 */
enum MembershipStatus: string
{
    case ACTIVE = 'ACTIVE';

    case SUSPENDED = 'SUSPENDED';
}
