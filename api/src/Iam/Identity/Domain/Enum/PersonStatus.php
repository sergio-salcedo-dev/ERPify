<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Domain\Enum;

/**
 * What an organization's register says about somebody: one word for two facts it does not own both of. The account's own
 * status, while it is anything but active, because then the person works nowhere; and what this organization decided
 * about them otherwise, which is where `SUSPENDED` comes from.
 */
enum PersonStatus: string
{
    case INVITED = 'INVITED';

    case ACTIVE = 'ACTIVE';

    case SUSPENDED = 'SUSPENDED';

    case DEACTIVATED = 'DEACTIVATED';

    case REVOKED = 'REVOKED';
}
