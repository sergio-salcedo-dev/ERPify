<?php

declare(strict_types=1);

namespace Erpify\Organization\Membership\Application;

use RuntimeException;
use Throwable;

/**
 * The stored roles could not be read, or were answered with something nobody can interpret. It is never turned into
 * "nothing found", which is the value that means the rows are clean.
 */
final class StoredMembershipRolesUnreadable extends RuntimeException
{
    public static function because(?Throwable $cause = null): self
    {
        return new self('Could not read "membership.roles", so nothing is known about the stored roles.', 0, $cause);
    }
}
