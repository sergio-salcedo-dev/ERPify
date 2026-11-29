<?php

declare(strict_types=1);

namespace Erpify\Backoffice\BankAccount\Application\Evidence;

use Erpify\Backoffice\BankAccount\Domain\Entity\BankAccount;
use Erpify\Backoffice\BankAccount\Domain\Exception\BankAccountEvidenceNotFound;
use Erpify\Backoffice\BankAccount\Domain\Exception\BankAccountNotFoundException;
use Erpify\Backoffice\BankAccount\Domain\Repository\BankAccountEvidenceRepository;
use Erpify\Backoffice\BankAccount\Domain\Repository\BankAccountRepository;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Uuid\Domain\InvalidUuidException;
use Erpify\Shared\Uuid\Domain\Uuid;

/**
 * Removes one evidence link of a bank account, so a document attached by mistake can be attached to the account it
 * belongs to. The document itself is untouched: it stays filed under its own retention and erasure, and only the link
 * goes, leaving its deletion row in the audit trail through the change capture.
 *
 * Under the account's row lock, the lock the attach and the account's removal take, so a detach is serialised with
 * both. Asks nothing of Documents: removing a link decides nothing about the document's state.
 */
final readonly class DetachBankAccountEvidence
{
    public function __construct(
        private BankAccountRepository $accounts,
        private BankAccountEvidenceRepository $evidence,
        private TransactionManager $transactionManager,
    ) {
    }

    /**
     * @throws InvalidUuidException         when either id is not a UUID (400)
     * @throws BankAccountNotFoundException when no account has that id (404)
     * @throws BankAccountEvidenceNotFound  when the account holds no link with that id (404)
     */
    public function detach(string $bankAccountId, string $linkId): void
    {
        Uuid::ensure($bankAccountId);
        Uuid::ensure($linkId);

        $this->transactionManager->transactional(function () use ($bankAccountId, $linkId): void {
            if (!$this->accounts->findByIdForUpdate($bankAccountId) instanceof BankAccount) {
                throw BankAccountNotFoundException::withId($bankAccountId);
            }

            $link = $this->evidence->findOnAccount($bankAccountId, $linkId)
                ?? throw BankAccountEvidenceNotFound::withId($linkId);

            $this->evidence->removeAll([$link]);
        });
    }
}
