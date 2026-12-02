<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use DateTimeImmutable;
use Erpify\Iam\Identity\Domain\Entity\OwedAdministratorAlert;
use Erpify\Iam\Identity\Domain\Entity\TotpFactor;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\Enum\AdministratorAlertKind;
use Erpify\Iam\Identity\Domain\Exception\SecondFactorIntegrityFailure;
use Erpify\Iam\Identity\Domain\RecoveryCodeAlgorithm;
use Erpify\Iam\Identity\Domain\Repository\OwedAdministratorAlertRepository;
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
 * {@see SecondStepVerdict::Unavailable}; so is one holding an enabled factor and no longer `ACTIVE` when the step
 * opens a session ({@see self::verifyActive()}). Without a factor the status is left to the flow's own wall (the
 * mint answers `account-suspended` / `account-deactivated`), and a re-proof never walls it, because the revocation
 * of a recovery secret is open to an identity in any status. The caller's own unit takes the identity's row
 * again afterwards; the two never overlap, so they cannot wait on each other. Because the count commits here, a
 * refused code is counted however the request ends, and an accepted code stays spent even if the operation it guards
 * is then refused. It decides nothing about the password and holds no password hasher: the code step adds no key
 * derivation to any outcome.
 *
 * **Every counted refusal does the same work.** Once a code is evaluated the budget is spent, the secret is opened and
 * the code matched once — also when the second step is locked, where the match is discarded — and the refusal is
 * counted on the factor row with one audit row; only the tenth consecutive refusal adds the lock, its row and the
 * alert the other administrators are owed about it ({@see OwedAdministratorAlert}), written in this unit so the lock
 * and its obligation commit together and whatever later happens to the factor's row leaves the alert owed. Two
 * refusals are not counted, and are answered alike: a code longer than any code is refused before anything is spent
 * (the request bodies of the session routes refuse it with a 422 that counts nothing either), and the code of the
 * step already accepted — its owner's own code repeated, not a guess — is refused with an audit row of its own and
 * no count (owner's decision of 2026-11-29).
 *
 * A missing code evaluates nothing: no budget, no count, no row. Nor does an identity without an enabled factor.
 *
 * **A recovery code is presented in the same `code` field and told apart by its shape** ({@see RecoveryCodeAlgorithm}):
 * the secret is opened once either way, and a recovery-shaped code is digested under it instead of matched. It is
 * spent by removing its digest from the factor row this unit holds, so two requests presenting one code cannot both
 * spend it; a recovery code that is not held is refused and counted like a wrong code. It is the one code a locked
 * factor still accepts, which is how its owner lifts the lock without an administrator, and its use is recorded
 * `SECOND_FACTOR_RECOVERY_CODE_USED` and owed a notice to the owner from the maintenance tick, never from this request.
 * The shape is the presenter's own choice, so the branch tells them nothing they did not send.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the identity, the factor, its secret, the algorithm, the budget,
 *                                                   the audit, the owed alert and the unit of work are the
 *                                                   participants of one decision
 */
final readonly class VerifySecondStep
{
    /** No code an authenticator shows is longer; the request bodies of the session routes bound it the same way. */
    public const int MAX_CODE_LENGTH = 32;

    private const string CODE_REFUSED_ACTION = 'SECOND_FACTOR_CODE_REFUSED';

    private const string CODE_REPLAYED_ACTION = 'SECOND_FACTOR_CODE_REPLAYED';

    private const string LOCKED_ACTION = 'SECOND_FACTOR_LOCKED';

    private const string RECOVERY_CODE_USED_ACTION = 'SECOND_FACTOR_RECOVERY_CODE_USED';

    public function __construct(
        private UserRepository $users,
        private TotpFactorRepository $factors,
        private TotpAlgorithm $totp,
        private RecoveryCodeAlgorithm $recoveryCodes,
        private TotpSecretVault $vault,
        private SecondFactorCodeBudget $budget,
        private AuditLogger $auditLogger,
        private TransactionManager $transactionManager,
        private Clock $clock,
        private OwedAdministratorAlertRepository $administratorAlerts,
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

            if (!$user instanceof User) {
                return SecondStepVerdict::Unavailable;
            }

            $factor = $this->factors->findByUserIdForUpdate($userId);

            if (!$factor instanceof TotpFactor || !$factor->isEnabled()) {
                return SecondStepVerdict::NotRequired;
            }

            [$verdict, $auditActions] = $this->evaluateForCaller($userId, $user, $factor, $code, $mustBeActive);

            foreach ($auditActions as $auditAction) {
                $this->recordAudit($auditAction, $userId);
            }

            return $verdict;
        });
    }

    /**
     * @return array{SecondStepVerdict, list<string>}
     */
    private function evaluateForCaller(
        string $userId,
        User $user,
        TotpFactor $factor,
        #[SensitiveParameter]
        ?string $code,
        bool $mustBeActive,
    ): array {
        // Only where a code is asked for: without a factor the session's own wall answers the status.
        if ($mustBeActive && !$user->isActive()) {
            return [SecondStepVerdict::Unavailable, []];
        }

        return $this->evaluate($userId, $factor, $code);
    }

    /**
     * Evaluates the presented code against the enabled factor whose row is held, and reports the verdict with the
     * audit actions it owes; the caller writes those inside the same unit, after the identity's locking read.
     *
     * @return array{SecondStepVerdict, list<string>}
     */
    private function evaluate(string $userId, TotpFactor $factor, #[SensitiveParameter] ?string $code): array
    {
        if (null === $code || '' === $code) {
            return [SecondStepVerdict::Missing, []];
        }

        if (\strlen($code) > self::MAX_CODE_LENGTH) {
            return [SecondStepVerdict::Refused, []];
        }

        $this->budget->spend($userId);

        $now = $this->clock->now();
        $secret = $this->vault->open($factor);
        $digest = $this->recoveryCodes->digest($secret, $code);

        return null !== $digest
            ? $this->evaluateRecoveryCode($factor, $digest, $now)
            : $this->evaluateTotpCode($factor, $secret, $code, $now);
    }

    /**
     * @return array{SecondStepVerdict, list<string>}
     */
    private function evaluateRecoveryCode(TotpFactor $factor, string $digest, DateTimeImmutable $now): array
    {
        return $factor->acceptRecoveryCode($digest, $now)
            ? $this->saved($factor, SecondStepVerdict::Accepted, [self::RECOVERY_CODE_USED_ACTION])
            : $this->refused($factor, $now);
    }

    /**
     * @return array{SecondStepVerdict, list<string>}
     */
    private function evaluateTotpCode(
        TotpFactor $factor,
        #[SensitiveParameter]
        string $secret,
        #[SensitiveParameter]
        string $code,
        DateTimeImmutable $now,
    ): array {
        // Matched with no replay filter, so the step a code matches is known whatever was accepted before.
        $step = $this->totp->matchingStep($secret, $code, $now, null);

        if (null !== $step && $step === $factor->lastAcceptedStep()) {
            return [SecondStepVerdict::Refused, [self::CODE_REPLAYED_ACTION]];
        }

        if ($this->accepts($factor, $step)) {
            $factor->acceptCode($step, $now);

            return $this->saved($factor, SecondStepVerdict::Accepted, []);
        }

        return $this->refused($factor, $now);
    }

    /**
     * Counts the refusal on the factor row; the tenth consecutive one locks it, owes the lock its own row and owes
     * the other administrators their alert. Every lock owes one, whatever the identity's roles: whether it holds
     * `ADMIN` is read when the alert is delivered, and the refusal does the same work for every identity.
     *
     * @return array{SecondStepVerdict, list<string>}
     */
    private function refused(TotpFactor $factor, DateTimeImmutable $now): array
    {
        $locked = $factor->recordRefusedCode($now);

        if ($locked) {
            $this->administratorAlerts->owe(
                OwedAdministratorAlert::owe(AdministratorAlertKind::SecondStepLock, $factor->userId()),
            );
        }

        return $this->saved(
            $factor,
            SecondStepVerdict::Refused,
            $locked ? [self::CODE_REFUSED_ACTION, self::LOCKED_ACTION] : [self::CODE_REFUSED_ACTION],
        );
    }

    /**
     * @param list<string> $auditActions
     *
     * @return array{SecondStepVerdict, list<string>}
     */
    private function saved(TotpFactor $factor, SecondStepVerdict $verdict, array $auditActions): array
    {
        $this->factors->save($factor);

        return [$verdict, $auditActions];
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
