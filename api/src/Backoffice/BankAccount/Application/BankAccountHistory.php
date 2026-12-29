<?php

declare(strict_types=1);

namespace Erpify\Backoffice\BankAccount\Application;

/**
 * What the event log remembers of an account whose row may be gone.
 */
interface BankAccountHistory
{
    /**
     * The organization the account is, or once was, of; null when no event names the id. The caller must not repeat the
     * answer to whoever asks for another organization.
     */
    public function organizationOf(string $bankAccountId): ?string;
}
