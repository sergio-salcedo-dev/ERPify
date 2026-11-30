<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Security;

use Erpify\Shared\ErrorContract\Domain\Exception\RateLimitExceeded;
use Erpify\Shared\ErrorContract\Infrastructure\Http\RateLimitSnapshot;
use Override;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * The per-identity budget on confirming a TOTP enrolment, consumed at the confirmation's controller edge before the
 * use case runs. **A bucket of its own, never {@see SecondFactorCodeThrottle}'s.** The confirmation is reachable
 * from a session whatever the identity holds — an enabled factor answers it 409 only once the use case has run — so
 * a shared bucket would let a stolen session drain the owner's code budget and answer the owner's own next sign-in,
 * carrying the right code, with a 429. Spending only once a pending factor is found would move the spend behind the
 * use case's row lock; a separate bucket keeps it in front of any row.
 *
 * It is an ATTENUATOR, never the wall: the wall is the per-enrolment cap counted on the factor row
 * ({@see \Erpify\Iam\Identity\Domain\Entity\TotpFactor::MAX_FAILED_CONFIRMATIONS}). The refusal reuses
 * {@see RateLimitExceeded} (429 `rate-limited`) and stamps its {@see RateLimitSnapshot} on the request, like the
 * other throttles.
 */
final readonly class SecondFactorConfirmThrottle implements SecondFactorProofBudget
{
    public function __construct(
        #[Autowire(service: 'limiter.second_factor_confirm_per_identity')]
        private RateLimiterFactoryInterface $perIdentityLimiter,
        private RequestStack $requestStack,
    ) {
    }

    /**
     * @throws RateLimitExceeded when this identity has spent its confirmation budget for the current window
     */
    #[Override]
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
