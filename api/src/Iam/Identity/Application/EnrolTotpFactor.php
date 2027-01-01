<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Closure;
use Erpify\Iam\Identity\Domain\Entity\TotpFactor;
use Erpify\Iam\Identity\Domain\Exception\InvalidCurrentPassword;
use Erpify\Iam\Identity\Domain\Exception\InvalidIdentityTransition;
use Erpify\Iam\Identity\Domain\Exception\InvalidSecondFactorCode;
use Erpify\Iam\Identity\Domain\Exception\SecondFactorAlreadyEnabled;
use Erpify\Iam\Identity\Domain\Exception\UserNotFound;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Identity\Domain\Repository\TotpFactorRepository;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Iam\Identity\Domain\TotpAlgorithm;
use Erpify\Shared\Audit\Application\AuditLogger;
use Erpify\Shared\Audit\Domain\AuditLevel;
use Erpify\Shared\Audit\Domain\AuditResource;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Uuid\Domain\Uuid;
use SensitiveParameter;

/**
 * Starts the signed-in identity's TOTP enrolment against a re-proof of the password it currently holds, and hands
 * back the shared secret for the one response that will ever carry it. The factor stays PENDING — it gates no
 * login — until {@see ConfirmTotpFactor} accepts a code computed from that secret.
 *
 * The ordering is the contract, the one {@see MintRecoverySecret} follows:
 *   1. Wall a non-`ACTIVE` identity.
 *   2. Refuse a wrong current password, and a missing or refused code when a factor is already enabled, BEFORE the
 *      enrolment's own unit opens: the code step commits a unit of its own first ({@see ProveCurrentPassword}). A
 *      refused re-proof takes no lock on the factor beyond that step's and writes nothing else, and every answer
 *      about the factor goes to a caller who has proved the password. (The factor's existence is not a secret from
 *      the account's own session: the confirmation route answers it.)
 *   3. Then lock the identity row and wall it again, since its status may have moved since the proof: user, then
 *      factor is the order every path that takes both agrees on ({@see TotpFactorRepository}). Sealing a new
 *      factor's secret INSERTs its keystore row (a scope no other transaction can know yet); restarting a pending
 *      one reads its live key and locks nothing in the keystore.
 *   4. Only then read the factor under `FOR UPDATE`: an enabled one is refused (replacing it would remove the
 *      owner's authenticator without the code the owner holds); a pending one is restarted under its own scope,
 *      which also restarts the time it stays confirmable; none is created with a fresh random scope.
 *
 * The secret is drawn by the algorithm port, sealed by {@see TotpSecretVault} and never held by the aggregate in
 * clear. The audit row is written inside the transaction, after the locking read of the identity: it records
 * THAT an enrolment started and nothing about the secret, and a failed write rolls the enrolment back before any
 * secret has been shown, so the owner simply retries.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the five refusals it declares are its published failure
 *                                                   vocabulary; the rest are the ports of one atomic act
 */
final readonly class EnrolTotpFactor
{
    private const string ENROLMENT_STARTED_ACTION = 'SECOND_FACTOR_ENROLMENT_STARTED';

    public function __construct(
        private UserRepository $users,
        private TotpFactorRepository $factors,
        private ProveCurrentPassword $proveCurrentPassword,
        private TotpAlgorithm $totp,
        private TotpSecretVault $vault,
        private AuditLogger $auditLogger,
        private TransactionManager $transactionManager,
        private Clock $clock,
    ) {
    }

    /**
     * @param Closure(HashedPassword): bool $verifyCurrent whether the submitted current password is the
     *                                                     stored credential
     * @param string|null                   $code          the code from the identity's second factor, required
     *                                                     when it already holds an enabled one
     *
     * @throws InvalidIdentityTransition  when the identity never had a credential (409)
     * @throws InvalidCurrentPassword     when the submitted current password does not match the stored one (403)
     * @throws InvalidSecondFactorCode    when the identity's factor is enabled and the code is missing or refused
     *                                    (403)
     * @throws SecondFactorAlreadyEnabled when the identity's factor is already enabled and the code was accepted
     *                                    (409)
     * @throws UserNotFound               when the id resolves to no identity (404)
     */
    public function enrol(
        string $userId,
        Closure $verifyCurrent,
        #[SensitiveParameter]
        ?string $code = null,
    ): TotpEnrolment {
        $now = $this->clock->now();

        // Proven before the enrolment's own unit: the password outside any lock, the code in a unit of its own.
        $user = $this->users->findById($userId) ?? throw UserNotFound::withId($userId);
        $user->ensureActive();

        $this->proveCurrentPassword->ensure($user, $verifyCurrent, $code);
        $proven = $user->passwordHash() ?? throw new InvalidCurrentPassword();

        return $this->transactionManager->transactional(
            function () use ($userId, $now, $proven): TotpEnrolment {
                $user = $this->users->findByIdForUpdate($userId) ?? throw UserNotFound::withId($userId);
                $user->ensureActive();
                $user->ensurePasswordIsStill($proven);

                $factor = $this->factors->findByUserIdForUpdate($userId);

                if ($factor instanceof TotpFactor && $factor->isEnabled()) {
                    throw new SecondFactorAlreadyEnabled();
                }

                $secret = $this->totp->newSecret();
                $scopeId = $factor instanceof TotpFactor ? $factor->scopeId() : Uuid::generate();
                $sealed = $this->vault->seal($scopeId, $userId, $secret);

                $factor?->restartEnrolment($sealed, $now);
                $factor ??= TotpFactor::enrol(Uuid::generate(), $userId, $scopeId, $sealed, $now);

                $this->factors->save($factor);
                $this->auditEnrolmentStarted($userId);

                return new TotpEnrolment(
                    $this->totp->encodedSecret($secret),
                    $this->totp->provisioningUri($secret, $user->email()),
                );
            },
        );
    }

    private function auditEnrolmentStarted(string $userId): void
    {
        $this->auditLogger->log(
            self::ENROLMENT_STARTED_ACTION,
            AuditLevel::SECURITY,
            AuditResource::of(FulfilIdentityErasure::SUBJECT_RESOURCE_TYPE, $userId),
        );
    }
}
