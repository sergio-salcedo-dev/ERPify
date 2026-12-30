<?php

declare(strict_types=1);

namespace Erpify\Iam\Invitation\Infrastructure\Security;

use Erpify\Iam\Identity\Domain\Email;
use Erpify\Shared\ErrorContract\Domain\Exception\RateLimitExceeded;
use Erpify\Shared\ErrorContract\Infrastructure\Http\RateLimitSnapshot;
use Erpify\Shared\Tenancy\Application\TenantContext;
use SensitiveParameter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * The budget on inviting one address, shared by every administrator of the organization and consumed at the controller
 * edge. An invitation that was taken back can be sent again, and each one mails the address: without a ceiling, taking
 * back and inviting again would be the way round the budget of {@see InvitationResendThrottle}.
 *
 * The key is an HMAC under `kernel.secret` of the organization and the canonical address: every spelling of one address
 * is one bucket, and the limiter keeps its key in a cache no erasure reaches. It carries the organization in context,
 * so what one spends is no other's, and a refusal says nothing about anybody else's invitations.
 *
 * It refuses out loud, as the resend does: whoever sees it is an administrator who has just sent those invitations.
 */
final readonly class InvitationCreateThrottle
{
    public function __construct(
        #[Autowire(service: 'limiter.invitation_create_per_address')]
        private RateLimiterFactoryInterface $perAddressLimiter,
        private RequestStack $requestStack,
        private TenantContext $tenant,
        #[Autowire(param: 'kernel.secret')]
        private string $secret,
    ) {
    }

    /**
     * @throws RateLimitExceeded when the address has been invited too often in the window
     */
    public function ensureWithinBudget(#[SensitiveParameter] string $email): void
    {
        $key = $this->keyOf($this->tenant->organizationId(), $email);
        $snapshot = RateLimitSnapshot::of($this->perAddressLimiter->create($key)->consume(), $key);

        if ($snapshot->accepted) {
            return;
        }

        $request = $this->requestStack->getCurrentRequest();

        if ($request instanceof Request) {
            $snapshot->stampOn($request);
        }

        throw $snapshot->refusal();
    }

    public function keyOf(string $organizationId, #[SensitiveParameter] string $email): string
    {
        return \hash_hmac(
            'sha256',
            \mb_strtolower($organizationId) . '|' . Email::from($email)->toString(),
            $this->secret,
        );
    }
}
