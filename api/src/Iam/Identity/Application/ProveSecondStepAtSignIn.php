<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\Exception\SecondFactorIntegrityFailure;
use Erpify\Iam\Identity\Domain\Exception\SecondFactorRequired;
use Erpify\Iam\Identity\Domain\Exception\SecondStepRefused;
use Erpify\Shared\ErrorContract\Domain\Exception\RateLimitExceeded;
use SensitiveParameter;

/**
 * The second step of the three pre-session flows — the sign-in, the reset completion and the recovery redemption —
 * taken in the same request as the credential it follows, so nothing about a half-finished sign-in is stored
 * anywhere (owner's decision of 2026-11-29): a request without a code is answered `second-factor-required` and the
 * client repeats it with one.
 *
 * Each caller verifies its credential first (the firewall the password, the reset its link, the redemption its
 * secret, each with its status wall) and calls this, with no unit of work open, before it spends anything, so a
 * request without a valid code consumes no link, replaces no password and establishes no session.
 * {@see VerifySecondStep} commits its own unit; an identity gone under its row lock, or holding an enabled factor and
 * no longer `ACTIVE` there, answers like a refused code.
 *
 * The answers are the sign-in's: a missing code is {@see SecondFactorRequired}, anything else that is not a pass the
 * uniform {@see SecondStepRefused}.
 */
final readonly class ProveSecondStepAtSignIn
{
    public function __construct(private VerifySecondStep $verifySecondStep)
    {
    }

    /**
     * @throws SecondFactorRequired         when the identity has an enabled factor and no code was presented (401)
     * @throws SecondStepRefused            when the code was refused, or the identity is gone or walled (uniform 401)
     * @throws RateLimitExceeded            when the identity's code budget is spent (429)
     * @throws SecondFactorIntegrityFailure when the factor's sealed secret cannot be opened (500)
     */
    public function prove(string $userId, #[SensitiveParameter] ?string $code): SecondStep
    {
        return match ($this->verifySecondStep->verifyActive($userId, $code)) {
            SecondStepVerdict::NotRequired => SecondStep::notRequired($userId),
            SecondStepVerdict::Accepted => SecondStep::accepted($userId),
            SecondStepVerdict::Missing => throw new SecondFactorRequired(),
            SecondStepVerdict::Refused, SecondStepVerdict::Unavailable => throw new SecondStepRefused(),
        };
    }
}
