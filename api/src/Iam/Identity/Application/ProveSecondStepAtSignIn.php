<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\Exception\SecondFactorIntegrityFailure;
use Erpify\Iam\Identity\Domain\Exception\SecondFactorRequired;
use Erpify\Iam\Identity\Domain\Exception\SecondStepRefused;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Shared\ErrorContract\Domain\Exception\RateLimitExceeded;
use Erpify\Shared\Persistence\Application\TransactionManager;
use SensitiveParameter;

/**
 * The second step of the three pre-session flows — the sign-in, the reset completion and the recovery redemption —
 * taken in the same request as the credential it follows, so nothing about a half-finished sign-in is stored
 * anywhere (owner's decision of 2026-11-29): a request without a code is answered `second-factor-required` and the
 * client repeats it with one.
 *
 * Each caller verifies its credential first (the firewall the password, the reset its link, the redemption its
 * secret, each with its status wall) and calls this before it spends anything, so a request without a valid code
 * consumes no link, replaces no password and establishes no session. This holds the identity's row and then the
 * factor's, in a unit of work of its own; an identity gone in between answers like a refused code.
 *
 * The answers are the sign-in's: a missing code is {@see SecondFactorRequired}, any refusal the uniform
 * {@see SecondStepRefused}, whose count commits before it propagates.
 */
final readonly class ProveSecondStepAtSignIn
{
    public function __construct(
        private UserRepository $users,
        private VerifySecondStep $verifySecondStep,
        private TransactionManager $transactionManager,
    ) {
    }

    /**
     * @throws SecondFactorRequired         when the identity has an enabled factor and no code was presented (401)
     * @throws SecondStepRefused            when the code was refused, or the identity is gone (uniform 401)
     * @throws RateLimitExceeded            when the identity's code budget is spent (429)
     * @throws SecondFactorIntegrityFailure when the factor's sealed secret cannot be opened (500)
     */
    public function prove(string $userId, #[SensitiveParameter] ?string $code): SecondStep
    {
        return $this->transactionManager->transactional(function () use ($userId, $code): SecondStep {
            if (!$this->users->findByIdForUpdate($userId) instanceof User) {
                throw new SecondStepRefused();
            }

            return match ($this->verifySecondStep->verifyHeld($userId, $code)) {
                SecondStepVerdict::NotRequired => SecondStep::notRequired($userId),
                SecondStepVerdict::Accepted => SecondStep::accepted($userId),
                SecondStepVerdict::Missing => throw new SecondFactorRequired(),
                SecondStepVerdict::Refused => throw new SecondStepRefused(),
            };
        });
    }
}
