<?php

declare(strict_types=1);

namespace Erpify\Backoffice\BankAccount\Application\Evidence;

use Erpify\Backoffice\BankAccount\Application\Command\MoveBankAccountEvidenceCommand;
use Erpify\Backoffice\BankAccount\Domain\Entity\BankAccount;
use Erpify\Backoffice\BankAccount\Domain\Exception\BankAccountEvidenceNotFound;
use Erpify\Backoffice\BankAccount\Domain\Exception\BankAccountNotFoundException;
use Erpify\Backoffice\BankAccount\Domain\Exception\EvidenceTargetAccountNotFound;
use Erpify\Backoffice\BankAccount\Domain\Repository\BankAccountEvidenceRepository;
use Erpify\Backoffice\BankAccount\Domain\Repository\BankAccountRepository;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Uuid\Domain\InvalidUuidException;
use Erpify\Shared\Uuid\Domain\Uuid;

/**
 * Moves one evidence link from the account it was attached to onto another, which is how a document attached to the
 * wrong account is corrected. A move and never a removal: a link can only change account, so a document filed as
 * evidence always proves some account, and that account's deletion and its holder's erasure keep refusing until the
 * document itself is erased. A removal would let an account be deleted, or its holder erased, while the certificate
 * proving it stayed filed and linked to nothing.
 *
 * Both accounts are locked `FOR UPDATE`, in ascending id order so two opposite moves cannot deadlock. That is the
 * lock the attach, the deletion and the subject erasure take, so a move is serialised with each of them on both ends.
 * Asks nothing of Documents: the document does not change, and neither do its retention terms, which its kind fixes.
 * A move onto a `CLOSED` account is accepted, as an attach is. A move onto the account that already holds the link
 * changes nothing and answers the same.
 */
final readonly class MoveBankAccountEvidence
{
    public function __construct(
        private BankAccountRepository $accounts,
        private BankAccountEvidenceRepository $evidence,
        private TransactionManager $transactionManager,
    ) {
    }

    /**
     * @throws InvalidUuidException          when either route id is not a UUID (400)
     * @throws BankAccountNotFoundException  when no account has the route's id (404)
     * @throws BankAccountEvidenceNotFound   when that account holds no link with that id (404)
     * @throws EvidenceTargetAccountNotFound when the link is found but no account has the body's id (422)
     */
    public function move(string $bankAccountId, string $linkId, MoveBankAccountEvidenceCommand $command): void
    {
        Uuid::ensure($bankAccountId);
        Uuid::ensure($linkId);
        Uuid::ensure($command->bankAccountId);
        $source = \strtolower($bankAccountId);
        $target = \strtolower($command->bankAccountId);

        $this->transactionManager->transactional(function () use ($source, $target, $linkId): void {
            $found = $this->lockBoth($source, $target);

            if (!($found[$source] ?? false)) {
                throw BankAccountNotFoundException::withId($source);
            }

            $link = $this->evidence->findOnAccount($source, $linkId)
                ?? throw BankAccountEvidenceNotFound::withId($linkId);

            if (!($found[$target] ?? false)) {
                throw EvidenceTargetAccountNotFound::withId($target);
            }

            if ($source === $target) {
                return;
            }

            $link->moveTo($target);
            $this->evidence->save($link);
        });
    }

    /**
     * Locks both rows before judging either, so the answer follows what the route names first (its account, then its
     * link) and only then the body's target, whichever id sorts first.
     *
     * @return array<string, bool> whether each locked id names an existing account
     */
    private function lockBoth(string $source, string $target): array
    {
        $ids = \array_unique([$source, $target]);
        \sort($ids);
        $found = [];

        foreach ($ids as $id) {
            $found[$id] = $this->accounts->findByIdForUpdate($id) instanceof BankAccount;
        }

        return $found;
    }
}
