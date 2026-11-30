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
 * The per-identity budget on disabling the second factor, consumed at the disable route's controller edge before the
 * use case runs. **A bucket of its own**: the route is reachable from a session whatever its holder knows, so a
 * shared bucket would let a stolen session drain the budget the owner's sign-in ({@see SecondFactorCodeThrottle}) or
 * enrolment confirmation ({@see SecondFactorConfirmThrottle}) needs. Draining this one stalls only the owner's own
 * disable for a window, which the shared password-proof budget spent beside it already allows.
 *
 * It is an ATTENUATOR, never the wall: the code the route verifies is counted on the factor row, by the same
 * persisted count the sign-in spends, and the second step behind it spends {@see SecondFactorCodeThrottle} for the
 * code it evaluates. The refusal reuses {@see RateLimitExceeded} (429 `rate-limited`) and stamps its
 * {@see RateLimitSnapshot} on the request, like the other throttles.
 */
final readonly class SecondFactorDisableThrottle implements SecondFactorProofBudget
{
    public function __construct(
        #[Autowire(service: 'limiter.second_factor_disable_per_identity')]
        private RateLimiterFactoryInterface $perIdentityLimiter,
        private RequestStack $requestStack,
    ) {
    }

    /**
     * @throws RateLimitExceeded when this identity has spent its disable budget for the current window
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
