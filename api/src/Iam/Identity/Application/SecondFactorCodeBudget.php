<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Shared\ErrorContract\Domain\Exception\RateLimitExceeded;

/**
 * The per-identity budget on presenting a second-factor code, spent once for every code that is evaluated and
 * before it is evaluated. An attenuator in front of the factor's persisted count, never the wall: the count decides
 * the lock, this only slows a burst. A port because the limiter is Infrastructure, and because the decision to spend
 * belongs to the one place that knows a code is about to be evaluated ({@see VerifySecondStep}).
 */
interface SecondFactorCodeBudget
{
    /**
     * @throws RateLimitExceeded when the identity has spent its budget for the current window (429)
     */
    public function spend(string $identityId): void;
}
