<?php

declare(strict_types=1);

namespace Erpify\Backoffice\Bank\Application;

use Erpify\Backoffice\Bank\Domain\Entity\Bank;
use Erpify\Backoffice\Bank\Domain\Exception\BankNotFoundException;
use Erpify\Backoffice\Bank\Domain\Repository\BankRepository;
use Erpify\Shared\Tenancy\Application\TenantContext;
use Erpify\Shared\Uuid\Domain\InvalidUuidException;
use Erpify\Shared\Uuid\Domain\Uuid;

/**
 * Loads a bank of the organization in context. Every use case that reads or writes one bank passes through here, so
 * another organization's bank answers all of them as one that never existed.
 */
final readonly class BankFinder
{
    public function __construct(
        private BankRepository $bankRepository,
        private TenantContext $tenant,
    ) {
    }

    /**
     * A malformed id is a request-target syntax error, surfaced as 400 `invalid-uuid`
     * (via {@see InvalidUuidException}); a well-formed id with no matching row is 404.
     *
     * @throws InvalidUuidException  when $id is not a well-formed RFC 4122 UUID
     * @throws BankNotFoundException when the organization has no bank with the given $id
     */
    public function find(string $id): Bank
    {
        Uuid::ensure($id);

        $bank = $this->bankRepository->findById($this->tenant->organizationId(), $id);

        if (!$bank instanceof Bank) {
            throw BankNotFoundException::withId($id);
        }

        return $bank;
    }

    /**
     * The bank held under its row lock (`FOR UPDATE`) until the surrounding transaction ends, read from the database
     * and never from the identity map. Must run inside a transaction. A bank that vanished since an earlier unlocked
     * read is the same 404 as one that never existed.
     *
     * @throws InvalidUuidException  when $id is not a well-formed RFC 4122 UUID
     * @throws BankNotFoundException when the organization has no bank with the given $id
     */
    public function findForUpdate(string $id): Bank
    {
        Uuid::ensure($id);

        $bank = $this->bankRepository->findByIdForUpdate($this->tenant->organizationId(), $id);

        if (!$bank instanceof Bank) {
            throw BankNotFoundException::withId($id);
        }

        return $bank;
    }
}
