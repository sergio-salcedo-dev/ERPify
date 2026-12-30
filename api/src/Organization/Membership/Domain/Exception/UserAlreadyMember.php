<?php

declare(strict_types=1);

namespace Erpify\Organization\Membership\Domain\Exception;

use Erpify\Shared\ErrorContract\Domain\Exception\Conflict;
use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;

/**
 * Raised when somebody is granted a second membership of an organization they already belong to.
 *
 * A `Conflict` (409): the request targets a valid resource but collides with the current state. Nobody gets
 * here by accepting an invitation in the ordinary way: whoever makes a member holds the address, and either refuses
 * one the organization has invited or ends the invitation. It is what an acceptance answers over rows that were
 * written otherwise.
 */
final class UserAlreadyMember extends DomainException implements Conflict
{
    public function __construct(string $userId)
    {
        parent::__construct(
            type: 'user-already-member',
            title: 'This user already belongs to the organization.',
            context: ['userId' => $userId],
        );
    }
}
