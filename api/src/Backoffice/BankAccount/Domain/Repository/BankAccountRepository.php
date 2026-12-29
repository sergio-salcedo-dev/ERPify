<?php

declare(strict_types=1);

namespace Erpify\Backoffice\BankAccount\Domain\Repository;

use Erpify\Backoffice\BankAccount\Domain\Entity\BankAccount;

/**
 * Aggregate-lifecycle port for bank accounts: the write surface (save/remove, plus a plain and a locking
 * read) and the referential-integrity count consumed by
 * {@see \Erpify\Backoffice\Bank\Application\BankDeleter}.
 * Paginated reads live on {@see BankAccountSearchRepository}; batched per-bank counts on the
 * read-only {@see BankAccountCounter}.
 *
 * An account is loaded by its organization and its id together: one that belongs to another organization is `null`,
 * exactly like one that does not exist.
 */
interface BankAccountRepository
{
    public function save(BankAccount $account): void;

    public function remove(BankAccount $account): void;

    public function findById(string $organizationId, string $id): ?BankAccount;

    /**
     * Loads the account under a pessimistic write lock, so two callers deciding the same aggregate's fate
     * serialise on its row: the second blocks until the first commits, then re-reads and finds whatever the
     * first left behind — a vanished row included, which resolves to `null` however the caller reached this
     * method. Subject erasure needs it because its two effects — removing the record and destroying the
     * scope's key — are one transaction whose second half cannot be replayed: a competitor that tombstones
     * the key between an unlocked read and this transaction's own flush meets the change capture sealing
     * PII under a key that no longer exists, so a request whose only honest answer is "already erased"
     * fails instead. Must run inside a transaction.
     */
    public function findByIdForUpdate(string $organizationId, string $id): ?BankAccount;

    public function countByBankId(string $organizationId, string $bankId): int;
}
