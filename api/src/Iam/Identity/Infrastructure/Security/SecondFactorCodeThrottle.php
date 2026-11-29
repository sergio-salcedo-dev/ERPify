<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Security;

use Erpify\Iam\Identity\Application\SecondFactorCodeBudget;
use Erpify\Shared\ErrorContract\Domain\Exception\RateLimitExceeded;
use Erpify\Shared\ErrorContract\Infrastructure\Http\RateLimitSnapshot;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * The per-identity budget on presenting a SECOND-FACTOR CODE, consumed before the code is evaluated: at the
 * enrolment confirmation's controller edge, and through {@see SecondFactorCodeBudget} by the second step of every
 * other route, which spends it only once it knows a code will be evaluated. Its own bucket rather than
 * {@see CurrentPasswordProofThrottle}'s, because it answers a different question: how many guesses at a six-digit
 * code an identity gets, not how many at its password. A wrong code feeds no persisted lockout.
 *
 * Every route that verifies a code spends this one bucket, so a stolen session cannot multiply its guesses by
 * spreading them across routes. It REFUSES OUT LOUD (429) everywhere, the pre-session flows included: a code is
 * evaluated there only once the credential it follows has been verified, so the 429 is visible only to a holder of
 * that credential, who already holds the identity it is keyed on.
 *
 * It is an ATTENUATOR, never the wall: `lock_factory: null` lets a burst of concurrent requests overrun it, and the
 * filesystem cache pool it lives in is reset on every deploy (`rate_limiter.yaml`). The walls are counted on the
 * factor row: the per-enrolment cap for the confirmation ({@see
 * \Erpify\Iam\Identity\Domain\Entity\TotpFactor::MAX_FAILED_CONFIRMATIONS}) and the consecutive-refusal lock
 * for an enabled factor ({@see \Erpify\Iam\Identity\Domain\Entity\TotpFactor::MAX_FAILED_CODES}).
 *
 * The refusal reuses {@see RateLimitExceeded} (429 `rate-limited`), so no marker joins the error contract, and it
 * stamps its {@see RateLimitSnapshot} on the request so the 429 carries the headers of the budget that said no.
 * The identity id stays inside the exception as its `limiterKey`, never in the body or the per-error log line.
 */
#[AsAlias(SecondFactorCodeBudget::class)]
final readonly class SecondFactorCodeThrottle implements SecondFactorCodeBudget
{
    public function __construct(
        #[Autowire(service: 'limiter.second_factor_code_per_identity')]
        private RateLimiterFactoryInterface $perIdentityLimiter,
        private RequestStack $requestStack,
    ) {
    }

    #[Override]
    public function spend(string $identityId): void
    {
        $this->ensureWithinBudget($identityId);
    }

    /**
     * @throws RateLimitExceeded when this identity has spent its budget for the current window
     */
    public function ensureWithinBudget(string $identityId): void
    {
        $snapshot = RateLimitSnapshot::of($this->perIdentityLimiter->create($identityId)->consume(), $identityId);

        if ($snapshot->accepted) {
            return;
        }

        $request = $this->requestStack->getCurrentRequest();

        if ($request instanceof Request) {
            $snapshot->stampOn($request);
        }

        throw $snapshot->refusal();
    }
}
