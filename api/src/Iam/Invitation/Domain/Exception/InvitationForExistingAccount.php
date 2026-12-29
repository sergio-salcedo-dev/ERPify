<?php

declare(strict_types=1);

namespace Erpify\Iam\Invitation\Domain\Exception;

use Erpify\Shared\ErrorContract\Domain\Exception\Conflict;
use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;

/**
 * The invited address already has an account with a password, and a new one was submitted. A `Conflict` (409): the link
 * is good and nothing was spent, so the same link works with the credentials of the account.
 *
 * It tells whoever holds the link that the account exists. That is who reads the mailbox of the account, and never
 * whoever sent the invitation.
 */
final class InvitationForExistingAccount extends DomainException implements Conflict
{
    public function __construct()
    {
        parent::__construct(
            type: 'invitation-for-existing-account',
            title: 'This address already has an account. Enter its password to join.',
        );
    }
}
