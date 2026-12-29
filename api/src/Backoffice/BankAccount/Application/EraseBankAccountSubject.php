<?php

declare(strict_types=1);

namespace Erpify\Backoffice\BankAccount\Application;

use Erpify\Backoffice\BankAccount\Application\Evidence\LiveEvidenceGuard;
use Erpify\Backoffice\BankAccount\Domain\Entity\BankAccount;
use Erpify\Backoffice\BankAccount\Domain\Repository\BankAccountRepository;
use Erpify\Shared\Audit\Application\AuditLogger;
use Erpify\Shared\Audit\Domain\AuditErasureEvidence;
use Erpify\Shared\Audit\Domain\AuditLevel;
use Erpify\Shared\Crypto\Application\Keystore;
use Erpify\Shared\Crypto\Domain\DestroyReason;
use Erpify\Shared\Crypto\Domain\EncryptionScopeId;
use Erpify\Shared\Crypto\Domain\KeyState;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Tenancy\Application\TenantContext;
use Erpify\Shared\Uuid\Domain\Uuid;

/**
 * GDPR "right to erasure" for a bank-account subject — the counterpart to actor erasure, never merged with
 * it (ADR D15): actor erasure forgets *who acted*; this forgets *whose data appears in the diff*. It does
 * two things: removes the live record and destroys the scope's data-encryption key, so the PII ciphertext
 * in the append-only trail becomes permanently unreadable while the rows, their order and their integrity
 * remain — the trail is never touched, only its key is destroyed.
 *
 * The two effects run in one transaction so they commit or roll back together (ADR D15 atomicity): removing
 * the live record captures a final `BANK_ACCOUNT_DELETED` change row — its PII sealed under the still-live
 * key — before the same transaction destroys that key, and the `GDPR_SUBJECT_ERASED` security entry commits
 * with them, so a destroyed key always has its evidence row. It is not a business deletion (no domain event,
 * no CLOSED-only lifecycle guard); the compliance record is that security entry plus the surviving,
 * now-unreadable change rows. Idempotent: a re-run finds nothing live and an already-destroyed key, erases
 * nothing and skips the self-audit.
 *
 * Keystore scopes name no organization, so for an account whose record is gone the event log says whose it was, and
 * what is not this organization's is never touched. {@see SubjectStanding} separates the answers, because an id nobody
 * recognises must not read as an erasure already done.
 *
 * A subject whose account still holds evidence that is not erased is refused with the deletion's own 409
 * (`bank-account-has-live-evidence`) before anything changes: the documents are erased one by one through their own
 * route first, never by this command.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class EraseBankAccountSubject
{
    private const string ERASURE_ACTION = AuditErasureEvidence::SUBJECT_ERASED;

    public function __construct(
        private BankAccountRepository $bankAccountRepository,
        private LiveEvidenceGuard $liveEvidence,
        private BankAccountHistory $history,
        private Keystore $keystore,
        private AuditLogger $auditLogger,
        private TransactionManager $transactionManager,
        private TenantContext $tenant,
    ) {
    }

    public function execute(string $bankAccountId): SubjectErasureResult
    {
        Uuid::ensure($bankAccountId);
        // `ensure()` accepts either case and canonicalises nothing, while keystore scopes compare exactly and
        // the change capture seals under the hydrated (lowercase) id: the scope is built from the canonical
        // spelling, or an upper-case id would tombstone a scope the data was never sealed under.
        $canonicalId = \strtolower($bankAccountId);
        $scope = EncryptionScopeId::forBankAccount($canonicalId);
        $organizationId = $this->tenant->organizationId();

        return $this->transactionManager->transactional(function () use (
            $organizationId,
            $canonicalId,
            $scope,
        ): SubjectErasureResult {
            // Locking read: it is what makes a second erasure of the same subject a no-op instead of a
            // failure. Unlocked, a competitor can destroy the scope's key between this read and the flush
            // below, and the change capture then seals the deletion snapshot under a tombstoned key.
            $account = $this->bankAccountRepository->findByIdForUpdate($organizationId, $canonicalId);
            $liveRecordErased = $account instanceof BankAccount;

            $standing = $this->standing($organizationId, $canonicalId, $scope, $liveRecordErased);

            if (SubjectStanding::ToErase !== $standing) {
                return SubjectErasureResult::untouched($scope->toString(), $standing);
            }

            if ($liveRecordErased) {
                // Evidence first, under the account's lock: a linked document that is not erased refuses the whole
                // erasure (409) before anything is removed or destroyed. The documents are never erased from here
                // (see LiveEvidenceGuard); an operator erases each through its own route, then runs this again.
                $this->liveEvidence->releaseAll($organizationId, $canonicalId);

                // Load-bearing: remove() flushes eagerly, so the final BANK_ACCOUNT_DELETED change row is
                // captured and sealed under the still-live key here, before destroy() below tombstones
                // it. A future lazy flush would move that capture past the destroy and break erasure.
                $this->bankAccountRepository->remove($account);
            }

            $keyDestroyed = $this->keystore->destroy($scope, DestroyReason::Erasure);

            $result = SubjectErasureResult::erased($scope->toString(), $liveRecordErased, $keyDestroyed);

            if ($result->erasedAnything()) {
                $this->auditLogger->log(self::ERASURE_ACTION, AuditLevel::SECURITY, null, [
                    'encryption_scope_id' => $result->encryptionScopeId,
                ]);
            }

            return $result;
        });
    }

    /**
     * What {@see execute()} would find, changing nothing. Evidence that is not erased is not looked at: it refuses the
     * erasure of a subject that stands {@see SubjectStanding::ToErase}.
     */
    public function standingOf(string $bankAccountId): SubjectStanding
    {
        Uuid::ensure($bankAccountId);
        $canonicalId = \strtolower($bankAccountId);
        $organizationId = $this->tenant->organizationId();

        return $this->transactionManager->transactional(fn (): SubjectStanding => $this->standing(
            $organizationId,
            $canonicalId,
            EncryptionScopeId::forBankAccount($canonicalId),
            $this->bankAccountRepository->findById($organizationId, $canonicalId) instanceof BankAccount,
        ));
    }

    /**
     * The keystore row is locked in the caller's transaction, the one that destroys the key, so a concurrent erasure
     * cannot change it in between; an absent row has nothing to lock, and a mint that lands after this read belongs to
     * a record created later. Another organization's row is not even locked.
     */
    private function standing(
        string $organizationId,
        string $canonicalId,
        EncryptionScopeId $scope,
        bool $holdsTheRecord,
    ): SubjectStanding {
        if ($holdsTheRecord) {
            return SubjectStanding::ToErase;
        }

        return match ($this->history->organizationOf($canonicalId)) {
            $organizationId => KeyState::Live === $this->keystore->lockState($scope)
                ? SubjectStanding::ToErase
                : SubjectStanding::NothingLeft,
            null => match ($this->keystore->lockState($scope)) {
                KeyState::Live => SubjectStanding::KeyWithoutOwner,
                KeyState::Tombstoned => SubjectStanding::KeyAlreadyDestroyed,
                KeyState::Absent => SubjectStanding::NeverHeld,
            },
            default => SubjectStanding::NeverHeld,
        };
    }
}
