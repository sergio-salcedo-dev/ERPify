<?php

declare(strict_types=1);

namespace Erpify\Iam\Invitation\Infrastructure\Security;

use Erpify\Shared\ErrorContract\Domain\Exception\RateLimitExceeded;
use Erpify\Shared\ErrorContract\Infrastructure\Http\RateLimitSnapshot;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * The budget on proving an account while accepting an invitation to its address, one for each account whichever link
 * and organization the attempt comes from, spent before the password is weighed.
 *
 * It is not {@see \Erpify\Iam\Identity\Infrastructure\Security\CurrentPasswordProofThrottle}, because of who spends it.
 * That one is reached with a session of the account and guards what its owner does in every organization; this one is
 * reached with a link, by whoever reads the mail, and draining it leaves the owner everything but accepting
 * invitations. The price is that the guesses it admits are on top of the other's, so it is the smaller of the two.
 *
 * It refuses out loud: whoever meets it holds a live link and has been asked for the password, so knows there is an
 * account. The key is an HMAC under `kernel.secret`, because the limiter keeps it in a cache no erasure reaches.
 */
final readonly class InvitationAccountProofThrottle
{
    public function __construct(
        #[Autowire(service: 'limiter.invitation_account_proof_per_account')]
        private RateLimiterFactoryInterface $perAccountLimiter,
        private RequestStack $requestStack,
        #[Autowire(param: 'kernel.secret')]
        private string $secret,
    ) {
    }

    /**
     * @throws RateLimitExceeded when the account has spent its budget for the current window
     */
    public function ensureWithinBudget(string $accountId): void
    {
        $key = \hash_hmac('sha256', \mb_strtolower($accountId), $this->secret);
        $snapshot = RateLimitSnapshot::of($this->perAccountLimiter->create($key)->consume(), $key);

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
