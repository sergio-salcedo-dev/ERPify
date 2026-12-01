<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Closure;
use Erpify\Iam\Identity\Domain\Entity\TotpFactor;
use Erpify\Iam\Identity\Domain\Exception\AccountDeactivated;
use Erpify\Iam\Identity\Domain\Exception\AccountSuspended;
use Erpify\Iam\Identity\Domain\Exception\InvalidCurrentPassword;
use Erpify\Iam\Identity\Domain\Exception\InvalidSecondFactorCode;
use Erpify\Iam\Identity\Domain\Exception\SecondFactorIntegrityFailure;
use Erpify\Iam\Identity\Domain\Exception\SecondFactorNotEnrolled;
use Erpify\Iam\Identity\Domain\Exception\UserNotFound;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Identity\Domain\Repository\AdministratorAddressBook;
use Erpify\Iam\Identity\Domain\Repository\TotpFactorRepository;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Audit\Application\AuditLogger;
use Erpify\Shared\Audit\Domain\AuditLevel;
use Erpify\Shared\Audit\Domain\AuditResource;
use Erpify\Shared\Crypto\Application\Keystore;
use Erpify\Shared\Crypto\Domain\DestroyReason;
use Erpify\Shared\ErrorContract\Domain\Exception\RateLimitExceeded;
use Erpify\Shared\Persistence\Application\TransactionManager;
use SensitiveParameter;

/**
 * Turns the signed-in identity's second factor off: the identity returns to signing in with its password alone, and
 * the factor's row — the sealed secret and every recovery code with it — is deleted, its key destroyed.
 *
 * **The password first, then a code of the factor being removed** (owner's decisions of 2026-11-28 and 2026-11-29,
 * Dc). {@see ProveCurrentPassword} verifies the password outside any lock and then takes the code — an app code or a
 * recovery code — through the one second step, in a unit of its own that commits before this one opens: a refused
 * code spends the factor's one persisted count, the same count the sign-in spends, so a locked factor refuses an app
 * code here too and a recovery code is what disables it then. Whoever holds only a session reaches neither the code
 * nor the count. A factor that is not enabled answers 409 `second-factor-not-enrolled`, to a caller who proved the
 * password.
 *
 * **The row and its key go in one transaction**, under the identity's row lock and then the factor's (the order
 * every path that takes both agrees on), then the keystore row through the destruction. The tombstone is labelled
 * {@see DestroyReason::CredentialRetired}: nobody was erased, so there is no erasure evidence for the subject-erasure
 * reconciler to match, and that reason is what keeps it out of the reconciliation (ADR `two-step-verification.md`
 * D8). The scope is the factor's random id, so the tombstone names nobody. `SECOND_FACTOR_DISABLED` is recorded after
 * the locking read; a failed write rolls back the deletion with it.
 *
 * **The owner is told, and so is what the deleted row still owed them** (director's decision, 2026-11-30). The
 * notices a factor's row accumulates go out from the maintenance tick, and deleting the row would drop them — the use
 * of the very recovery code that proved this disable included. So the owed facts are read under the factor's row lock
 * just before the deletion ({@see UntoldSecondStepFacts}), and after the commit one best-effort mail tells the owner
 * that two-step verification was turned off together with those facts, with nothing exercisable in it. No session is
 * revoked: the act removes a factor rather than replacing a credential an attacker could be holding a session on, and
 * the mail is the owner's signal (ADR D8). A lock nobody had been told about is the one owed fact that has a second
 * audience: when the identity holds `ADMIN`, every other active administrator is alerted after the commit too, as the
 * tick would have done, because a recovery code that lifts a lock and then proves this disable would otherwise retire
 * the administrators' alert along with the row.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the refusals it declares are its published failure vocabulary;
 *                                                   the rest are the ports of one atomic act
 */
final readonly class DisableTotpFactor
{
    private const string DISABLED_ACTION = 'SECOND_FACTOR_DISABLED';

    public function __construct(
        private UserRepository $users,
        private TotpFactorRepository $factors,
        private ProveCurrentPassword $proveCurrentPassword,
        private Keystore $keystore,
        private AuditLogger $auditLogger,
        private SendSecondStepNoticeEmailBestEffort $notices,
        private AdministratorAddressBook $administrators,
        private TransactionManager $transactionManager,
    ) {
    }

    /**
     * @param Closure(HashedPassword): bool $verifyCurrent whether the submitted current password is the stored one
     * @param string|null                   $code          an app code or a recovery code of the factor
     *
     * @throws AccountSuspended             when the identity is SUSPENDED (403)
     * @throws AccountDeactivated           when the identity is DEACTIVATED or still INVITED (403)
     * @throws InvalidCurrentPassword       when the submitted current password does not match the stored one (403)
     * @throws InvalidSecondFactorCode      when the code is missing or refused (403); a refusal's count has committed
     * @throws RateLimitExceeded            when a code is evaluated past the identity's code budget (429)
     * @throws SecondFactorNotEnrolled      when the identity holds no enabled factor (409)
     * @throws SecondFactorIntegrityFailure when the factor's sealed secret cannot be opened (500)
     * @throws UserNotFound                 when the id resolves to no identity (404)
     */
    public function disable(string $userId, Closure $verifyCurrent, #[SensitiveParameter] ?string $code): void
    {
        $user = $this->users->findById($userId) ?? throw UserNotFound::withId($userId);
        $user->ensureActive();

        if (!$this->proveCurrentPassword->ensure($user, $verifyCurrent, $code)->codeAccepted) {
            throw new SecondFactorNotEnrolled();
        }

        [$ownerEmail, $untold, $isAdministrator] = $this->transactionManager->transactional(function () use (
            $userId,
        ): array {
            $user = $this->users->findByIdForUpdate($userId) ?? throw UserNotFound::withId($userId);
            $user->ensureActive();

            $factor = $this->factors->findByUserIdForUpdate($userId);

            if (!$factor instanceof TotpFactor || !$factor->isEnabled()) {
                throw new SecondFactorNotEnrolled();
            }

            // Read under the factor's lock, before the row that holds them goes.
            $untold = UntoldSecondStepFacts::owedBy($factor);

            // The row first (the remove flushes), then the key, in the same transaction: both commit or neither.
            $this->factors->remove($factor);
            $this->keystore->destroy(TotpSecretVault::scopeOf($factor->scopeId()), DestroyReason::CredentialRetired);
            $this->auditDisabled($userId);

            return [$user->email(), $untold, \in_array(Role::ADMIN, $user->roles(), true)];
        });

        $this->notices->sendFactorDisabledNotice($ownerEmail, $untold);

        if ($untold->lockUntold && $isAdministrator) {
            $this->alertAdministrators($userId);
        }
    }

    private function alertAdministrators(string $userId): void
    {
        foreach ($this->administrators->activeAdministratorsOtherThan($userId) as $administrator) {
            $this->notices->sendAdministratorAlert($administrator);
        }
    }

    private function auditDisabled(string $userId): void
    {
        $this->auditLogger->log(
            self::DISABLED_ACTION,
            AuditLevel::SECURITY,
            AuditResource::of(FulfilIdentityErasure::SUBJECT_RESOURCE_TYPE, $userId),
        );
    }
}
