<?php

declare(strict_types=1);

namespace Erpify\Backoffice\BankAccount\Application;

/**
 * What the event log remembers of an account whose row may be gone.
 */
interface BankAccountHistory
{
    /**
     * Whether the account is, or once was, of this organization. False both for another organization's account and for
     * an id that never named one: the caller cannot tell them apart.
     */
    public function belongedTo(string $organizationId, string $bankAccountId): bool;
}
