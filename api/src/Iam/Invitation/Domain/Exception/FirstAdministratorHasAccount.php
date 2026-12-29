<?php

declare(strict_types=1);

namespace Erpify\Iam\Invitation\Domain\Exception;

use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;

/**
 * The address of the first administrator is that of a person who already has an account, who can belong to one
 * organization only. An invitation would be one they could not accept, to an organization nobody could administer.
 *
 * Marker-less by design: only the host provisions organizations, so no request answers it, and what it says of the
 * address is what the host's operator could read in the database.
 */
final class FirstAdministratorHasAccount extends DomainException
{
    public function __construct()
    {
        parent::__construct(
            type: 'first-administrator-has-account',
            title: 'That address already has an account, and a person can belong to one organization only. Give the '
                . 'address of somebody with no account.',
        );
    }
}
