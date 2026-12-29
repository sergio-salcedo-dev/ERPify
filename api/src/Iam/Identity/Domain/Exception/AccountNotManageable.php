<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Domain\Exception;

use Erpify\Shared\ErrorContract\Domain\Exception\Conflict;
use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;

/**
 * Raised when an administrator asks for an act on the whole account of somebody whose account is not only this
 * organization's. A `Conflict` (409): the person is in the register and the caller may manage people.
 *
 * It names no organization, nor that there is another one. That the act was refused still tells it, and no wording
 * avoids that: an act accepted for some people and refused for others tells them apart.
 */
final class AccountNotManageable extends DomainException implements Conflict
{
    public function __construct()
    {
        parent::__construct(
            type: 'account-not-manageable',
            title: 'This account can only be changed by the person it belongs to.',
        );
    }
}
