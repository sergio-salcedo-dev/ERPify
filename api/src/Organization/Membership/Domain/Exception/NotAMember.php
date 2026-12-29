<?php

declare(strict_types=1);

namespace Erpify\Organization\Membership\Domain\Exception;

use Erpify\Shared\ErrorContract\Domain\Exception\Conflict;
use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;

/**
 * Raised when an act on somebody's membership finds none in the organization. A `Conflict` (409) and not a missing
 * target: the register also lists a person whose invitation was withdrawn, who is there and is a member of nothing.
 */
final class NotAMember extends DomainException implements Conflict
{
    public function __construct(string $userId)
    {
        parent::__construct(
            type: 'not-a-member',
            title: 'This person is not a member of the organization.',
            context: ['userId' => $userId],
        );
    }
}
