<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\Entity\TotpFactor;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\Exception\SecondFactorIntegrityFailure;
use Erpify\Iam\Identity\Domain\Repository\TotpFactorRepository;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Iam\Identity\Domain\TotpAlgorithm;
use Erpify\Shared\Audit\Application\AuditLogger;
use Erpify\Shared\Audit\Domain\AuditLevel;
use Erpify\Shared\Audit\Domain\AuditResource;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\ErrorContract\Domain\Exception\RateLimitExceeded;
use Erpify\Shared\Persistence\Application\TransactionManager;
use SensitiveParameter;

/**
 * The second step, decided once for every path that asks for it: the sign-in, the reset completion and the
 * recovery redemption ({@see ProveSecondStepAtSignIn}), and every route that re-proves a password
 * ({@see ProveCurrentPassword}).
 *
 * **Called after the credential the code follows has been verified, and with no unit of work open.** It runs and
 * COMMITS a unit of its own, before the caller's business operation (owner's decision of 2026-11-29): it takes the
 * identity's row and then the factor's under `FOR UPDATE`, the erasure's lock order. An identity gone by then is
 * {@see SecondStepVerdict::Unavailable}; so is one no longer `ACTIVE` when the step opens a session
 * ({@see self::verifyActive()}) — a re-proof does not wall it, because the revocation of a recovery secret is open
 * to an identity in any status. The caller's own unit takes the identity's row
 * again afterwards; the two never overlap, so they cannot wait on each other. Because the count commits here, a
 * refused code is counted however the request ends, and an accepted code stays spent even if the operation it guards
 * is then refused. It decides nothing about the password and holds no password hasher: the code step adds no key
 * derivation to any outcome.
 *
 * **Every counted refusal does the same work.** Once a code is evaluated the budget is spent, the secret is opened and
 * the code matched once — also when the second step is locked, where the match is discarded — and the refusal is
 * counted on the factor row with one audit row; only the tenth consecutive refusal adds the lock and its row. Two
 * refusals are not counted, and are answered alike: a code longer than any code is refused before anything is spent
 * (the request bodies of the session routes refuse it with a 422 that counts nothing either), and the code of the
 * step already accepted — its owner's own code repeated, not a guess — is refused with an audit row of its own and
 * no count (owner's decision of 2026-11-29).
 *
 * A missing code evaluates nothing: no budget, no count, no row. Nor does an identity without an enabled factor.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the identity, the factor, its secret, the algorithm, the budget,
 *                                                   the audit and the unit of work are the participants of one decision
 */
final readonly class VerifySecondStep
{
    /** No code an authenticator shows is longer; the request bodies of the session routes bound it the same way. */
    public const int MAX_CODE_LENGTH = 32;

    private const string CODE_REFUSED_ACTION = 'SECOND_FACTOR_CODE_REFUSED';

    private const string CODE_REPLAYED_ACTION = 'SECOND_FACTOR_CODE_REPLAYED';

    private const string LOCKED_ACTION = 'SECOND_FACTOR_LOCKED';

    public function __construct(
        private UserRepository $users,
        private TotpFactorRepository $factors,
        private TotpAlgorithm $totp,
        private TotpSecretVault $vault,
        private SecondFactorCodeBudget $budget,
        private AuditLogger $auditLogger,
        private TransactionManager $transactionManager,
        private Clock $clock,
    ) {
    }

    /**
     * The step of a re-proof: the identity must still exist.
     *
     * @throws RateLimitExceeded            when a code is evaluated past the identity's code budget (429); nothing
     *                                      is counted
     * @throws SecondFactorIntegrityFailure when the factor's sealed secret cannot be opened (500)
     */
    public function verify(string $userId, #[SensitiveParameter] ?string $code): SecondStepVerdict
    {
        return $this->decide($userId, $code, false);
    }

    /**
     * The step of a flow that opens a session: the identity must still be `ACTIVE` under its row lock.
     *
     * @throws RateLimitExceeded            when a code is evaluated past the identity's code budget (429); nothing
     *                                      is counted
     * @throws SecondFactorIntegrityFailure when the factor's sealed secret cannot be opened (500)
     */
    public function verifyActive(string $userId, #[SensitiveParameter] ?string $code): SecondStepVerdict
    {
        return $this->decide($userId, $code, true);
    }

    private function decide(
        string $userId,
        #[SensitiveParameter]
        ?string $code,
        bool $mustBeActive,
    ): SecondStepVerdict {
        return $this->transactionManager->transactional(function () use (
            $userId,
            $code,
            $mustBeActive,
        ): SecondStepVerdict {
            $user = $this->users->findByIdForUpdate($userId);

            if (!$user instanceof User || ($mustBeActive && !$user->isActive())) {
                return SecondStepVerdict::Unavailable;
            }

            $factor = $this->factors->findByUserIdForUpdate($userId);

            if (!$factor instanceof TotpFactor || !$factor->isEnabled()) {
                return SecondStepVerdict::NotRequired;
            }

            if (null === $code || '' === $code) {
                return SecondStepVerdict::Missing;
            }

            if (\strlen($code) > self::MAX_CODE_LENGTH) {
                return SecondStepVerdict::Refused;
            }

            $this->budget->spend($userId);

            $now = $this->clock->now();
            // Matched with no replay filter, so the step a code matches is known whatever was accepted before.
            $step = $this->totp->matchingStep($this->vault->open($factor), $code, $now, null);
            $lastAccepted = $factor->lastAcceptedStep();

            if (null !== $step && $step === $lastAccepted) {
                $this->recordAudit(self::CODE_REPLAYED_ACTION, $userId);

                return SecondStepVerdict::Refused;
            }

            if ($this->accepts($factor, $step)) {
                $factor->acceptCode($step, $now);
                $this->factors->save($factor);

                return SecondStepVerdict::Accepted;
            }

            $locked = $factor->recordRefusedCode($now);
            $this->factors->save($factor);
            $this->recordAudit(self::CODE_REFUSED_ACTION, $userId);

            if ($locked) {
                $this->recordAudit(self::LOCKED_ACTION, $userId);
            }

            return SecondStepVerdict::Refused;
        });
    }

    /**
     * A matched step is accepted only on an unlocked factor and strictly after the last accepted step.
     *
     * @phpstan-assert-if-true int $step
     */
    private function accepts(TotpFactor $factor, ?int $step): bool
    {
        $lastAccepted = $factor->lastAcceptedStep();

        return null !== $step
            && !$factor->isSecondStepLocked()
            && (null === $lastAccepted || $step > $lastAccepted);
    }

    private function recordAudit(string $action, string $userId): void
    {
        $this->auditLogger->log(
            $action,
            AuditLevel::SECURITY,
            AuditResource::of(FulfilIdentityErasure::SUBJECT_RESOURCE_TYPE, $userId),
        );
    }
}
