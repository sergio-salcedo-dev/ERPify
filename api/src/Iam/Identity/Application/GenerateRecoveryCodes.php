<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Closure;
use Erpify\Iam\Identity\Domain\Entity\TotpFactor;
use Erpify\Iam\Identity\Domain\Exception\InvalidCurrentPassword;
use Erpify\Iam\Identity\Domain\Exception\InvalidIdentityTransition;
use Erpify\Iam\Identity\Domain\Exception\InvalidSecondFactorCode;
use Erpify\Iam\Identity\Domain\Exception\SecondFactorIntegrityFailure;
use Erpify\Iam\Identity\Domain\Exception\SecondFactorNotEnrolled;
use Erpify\Iam\Identity\Domain\Exception\UserNotFound;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Identity\Domain\MailRecipient;
use Erpify\Iam\Identity\Domain\RecoveryCodeAlgorithm;
use Erpify\Iam\Identity\Domain\Repository\TotpFactorRepository;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Shared\Audit\Application\AuditLogger;
use Erpify\Shared\Audit\Domain\AuditLevel;
use Erpify\Shared\Audit\Domain\AuditResource;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\ErrorContract\Domain\Exception\RateLimitExceeded;
use Erpify\Shared\Persistence\Application\TransactionManager;
use SensitiveParameter;

/**
 * Issues a fresh set of recovery codes for the signed-in identity's enabled second factor, against a re-proof of the
 * password it holds, and hands them back for the one response that will ever carry them. Every code of an earlier
 * issue stops being accepted in the same transaction. It is also how a factor enabled before recovery codes existed
 * gets its first ones (owner's decision of 2026-11-28).
 *
 * The ordering is {@see EnrolTotpFactor}'s:
 *   1. Wall a non-`ACTIVE` identity.
 *   2. Re-prove the password and then the code of the enabled factor ({@see ProveCurrentPassword}) before this unit
 *      opens; the code step commits a unit of its own, and a recovery code presented there is spent there, before
 *      the issue that replaces it. A proof that accepted no code — the factor was pending or absent when the step
 *      read it — issues nothing (409), even if a confirmation enables the factor before this unit opens: codes are
 *      only ever issued behind a code of the factor they belong to.
 *   3. Lock the identity row and wall it again, then the factor row: user, then factor, the order every path that
 *      takes both agrees on. A factor that is not enabled has no codes to issue (409 `second-factor-not-enrolled`),
 *      answered only to a caller who proved the password.
 *   4. Issue the codes under the factor's opened secret, keep their digests on the row, and record
 *      `SECOND_FACTOR_RECOVERY_CODES_GENERATED` after the locking read; a failed write rolls the issue back before
 *      any code has been shown, so the owner simply retries.
 *   5. After the commit, mail the owner that the codes were replaced, best effort and with nothing exercisable in
 *      it (director's decision, 2026-11-30): whoever regenerates the codes holds the password and a code of the
 *      factor, and the owner hears of it the way an activation is heard of.
 *
 * Two requests racing to regenerate both succeed in turn and the one committed last holds the live codes, so the
 * response that arrived last is the one to keep; the client offers the act once and shows that response
 * (ADR `two-step-verification.md` D7).
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the refusals it declares are its published failure vocabulary;
 *                                                   the rest are the ports of one atomic act
 */
final readonly class GenerateRecoveryCodes
{
    private const string GENERATED_ACTION = 'SECOND_FACTOR_RECOVERY_CODES_GENERATED';

    public function __construct(
        private UserRepository $users,
        private TotpFactorRepository $factors,
        private ProveCurrentPassword $proveCurrentPassword,
        private RecoveryCodeAlgorithm $recoveryCodes,
        private TotpSecretVault $vault,
        private AuditLogger $auditLogger,
        private SendSecondStepNoticeEmailBestEffort $notices,
        private TransactionManager $transactionManager,
        private Clock $clock,
    ) {
    }

    /**
     * @param Closure(HashedPassword): bool $verifyCurrent whether the submitted current password is the stored one
     * @param string|null                   $code          the code from the identity's enabled factor, an app code or a
     *                                                     recovery code
     *
     * @throws InvalidIdentityTransition    when the identity never had a credential (409)
     * @throws InvalidCurrentPassword       when the submitted current password does not match the stored one (403)
     * @throws InvalidSecondFactorCode      when the factor is enabled and the code is missing or refused (403)
     * @throws RateLimitExceeded            when a code is evaluated past the identity's code budget (429)
     * @throws SecondFactorNotEnrolled      when the identity held no enabled factor when its code was asked for (409)
     * @throws SecondFactorIntegrityFailure when the factor's sealed secret cannot be opened (500)
     * @throws UserNotFound                 when the id resolves to no identity (404)
     *
     * @return list<string> the codes, in the form their owner reads them
     */
    public function generate(string $userId, Closure $verifyCurrent, #[SensitiveParameter] ?string $code = null): array
    {
        $user = $this->users->findById($userId) ?? throw UserNotFound::withId($userId);
        $user->ensureActive();

        if (!$this->proveCurrentPassword->ensure($user, $verifyCurrent, $code)->codeAccepted) {
            throw new SecondFactorNotEnrolled();
        }

        $proven = $user->passwordHash() ?? throw new InvalidCurrentPassword();

        [$owner, $codes] = $this->transactionManager->transactional(
            function () use ($userId, $proven): array {
                $user = $this->users->findByIdForUpdate($userId) ?? throw UserNotFound::withId($userId);
                $user->ensureActive();
                $user->ensurePasswordIsStill($proven);

                $factor = $this->factors->findByUserIdForUpdate($userId);

                if (!$factor instanceof TotpFactor || !$factor->isEnabled()) {
                    throw new SecondFactorNotEnrolled();
                }

                $issued = $this->recoveryCodes->issue($this->vault->open($factor));
                $factor->replaceRecoveryCodes($issued->digests, $this->clock->now());
                $this->factors->save($factor);
                $this->auditGenerated($userId);

                return [new MailRecipient($userId, $user->email()), $issued->codes];
            },
        );

        $this->notices->sendRecoveryCodesReplacedNotice($owner);

        return $codes;
    }

    private function auditGenerated(string $userId): void
    {
        $this->auditLogger->log(
            self::GENERATED_ACTION,
            AuditLevel::SECURITY,
            AuditResource::of(FulfilIdentityErasure::SUBJECT_RESOURCE_TYPE, $userId),
        );
    }
}
