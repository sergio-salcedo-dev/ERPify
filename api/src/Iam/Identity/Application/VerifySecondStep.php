<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\Entity\TotpFactor;
use Erpify\Iam\Identity\Domain\Exception\SecondFactorIntegrityFailure;
use Erpify\Iam\Identity\Domain\Repository\TotpFactorRepository;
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
 * **Called only after the credential the code follows has been verified, and with the identity's row held.** The
 * caller owns that order; this takes the factor row under `FOR UPDATE` second, in the lock order the erasure takes,
 * inside a unit of work of its own that nests in the caller's. It decides nothing about the password and holds no
 * password hasher: the code step adds no key derivation to any outcome, so the cost of a request stays the one
 * password verification its credential already paid.
 *
 * **Every refusal does the same work.** Once a code is evaluated the budget is spent, the secret is opened and the
 * code is matched — also when the second step is locked, where the match is discarded — and the refusal is counted
 * on the factor row with one audit row. A wrong, replayed, malformed or out-of-window code and a locked factor are
 * therefore one shape of work; only the tenth consecutive refusal adds the lock and its row.
 *
 * **The count commits although the request fails.** This returns {@see SecondStepVerdict::Refused} rather than
 * throwing; the caller's refusal is a {@see \Erpify\Shared\Persistence\Domain\CommittedRefusal}, so the count and its
 * audit row are committed with the caller's unit before the refusal propagates.
 *
 * A missing code evaluates nothing: no budget, no count, no row. Nor does an identity without an enabled factor.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the factor, its secret, the algorithm, the budget, the audit and
 *                                                   the unit of work are the participants of one decision
 */
final readonly class VerifySecondStep
{
    private const string CODE_REFUSED_ACTION = 'SECOND_FACTOR_CODE_REFUSED';

    private const string LOCKED_ACTION = 'SECOND_FACTOR_LOCKED';

    public function __construct(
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
     * @throws RateLimitExceeded            when a code is evaluated past the identity's code budget (429); nothing
     *                                      is counted
     * @throws SecondFactorIntegrityFailure when the factor's sealed secret cannot be opened (500)
     */
    public function verifyHeld(string $userId, #[SensitiveParameter] ?string $code): SecondStepVerdict
    {
        return $this->transactionManager->transactional(function () use ($userId, $code): SecondStepVerdict {
            $factor = $this->factors->findByUserIdForUpdate($userId);

            if (!$factor instanceof TotpFactor || !$factor->isEnabled()) {
                return SecondStepVerdict::NotRequired;
            }

            if (null === $code || '' === $code) {
                return SecondStepVerdict::Missing;
            }

            $this->budget->spend($userId);

            $now = $this->clock->now();
            $step = $this->totp->matchingStep($this->vault->open($factor), $code, $now, $factor->lastAcceptedStep());

            if (null !== $step && !$factor->isSecondStepLocked()) {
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

    private function recordAudit(string $action, string $userId): void
    {
        $this->auditLogger->log(
            $action,
            AuditLevel::SECURITY,
            AuditResource::of(FulfilIdentityErasure::SUBJECT_RESOURCE_TYPE, $userId),
        );
    }
}
