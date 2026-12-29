<?php

declare(strict_types=1);

namespace Erpify\Organization\Membership\Domain\Exception;

use Erpify\Organization\Membership\Domain\Enum\MembershipStatus;
use Erpify\Shared\ErrorContract\Domain\Exception\Conflict;
use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;

/**
 * Raised when a membership is asked for a status it already has. A `Conflict` (409), as the identity's own
 * illegal transition is.
 */
final class InvalidMembershipTransition extends DomainException implements Conflict
{
    public static function from(MembershipStatus $from, MembershipStatus $to): self
    {
        return new self(
            type: 'invalid-membership-transition',
            title: \sprintf('Cannot transition a membership from %s to %s.', $from->value, $to->value),
        );
    }
}
