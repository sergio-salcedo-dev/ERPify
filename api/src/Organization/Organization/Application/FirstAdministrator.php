<?php

declare(strict_types=1);

namespace Erpify\Organization\Organization\Application;

use SensitiveParameter;

/**
 * Gives an organization that is being created its first administrator. Whoever holds the accounts implements it, so
 * this context names nobody's account.
 */
interface FirstAdministrator
{
    /**
     * MUST run inside the transaction that creates the organization, with that organization in context. It throws when
     * the address cannot be given one, and nothing of the organization is left then.
     */
    public function invite(#[SensitiveParameter] string $address): FirstAdministratorInvitation;
}
