<?php

declare(strict_types=1);

namespace Erpify\Iam\Invitation\Infrastructure\Security;

use Erpify\Iam\Invitation\Domain\Repository\InvitationRepository;
use Erpify\Shared\Audit\Application\ActorContextFactory;
use Erpify\Shared\Audit\Domain\ActorContext;
use Erpify\Shared\ErrorContract\Domain\Exception\RateLimitExceeded;
use Erpify\Shared\ErrorContract\Infrastructure\Http\RateLimitSnapshot;
use Erpify\Shared\Tenancy\Application\TenantContext;
use SensitiveParameter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * The budgets on the console's invitation resend, consumed at the controller edge before the use case runs. Every
 * resend mails the invitee and kills the link they already hold, so two buckets bound it:
 *  - per invitee, shared by every administrator of one organization — how often one person's
 *    working link can be destroyed and their mailbox written to, whoever asks;
 *  - per caller and invitee — the share of that bucket one identity may spend, so a single session, stolen or not,
 *    cannot drain the shared bucket and hold every other administrator's resend of that person shut.
 * The caller's share is spent first: a caller over its share is refused without touching the shared bucket.
 *
 * Both keys carry the organization in context, never one the request named: an administrator who names a person of
 * another organization spends a bucket nobody there reads, so they can neither hold that organization's resend shut
 * nor learn from a 429 that somebody else is being resent. An id of another organization and one nobody has are
 * therefore answered alike before and after the budget is spent.
 *
 * **They count the address and not the row it is shown by.** An address that is taken back and invited again is shown
 * by another id, and a budget by id would start again with it. An id that shows no pending invitation of the
 * organization counts by itself: there is nothing to send, and the answer is the use case's.
 *
 * Both keys are HMACs under `kernel.secret`, because the limiter serialises its key into the bucket it stores in the
 * cache pool, where it lives for up to two windows and no erasure path reaches it. The caller hands it a well-formed
 * UUID: a malformed one is answered 400 before any budget is touched.
 *
 * It refuses out loud with the shared {@see RateLimitExceeded} (429 `rate-limited`) and stamps the refusing
 * bucket's {@see RateLimitSnapshot} on the request, so the response carries the `Retry-After` of the budget that
 * said no. The route sits behind an administrator session that can already read the register, so a per-target
 * 429 discloses nothing that session could not learn.
 */
final readonly class InvitationResendThrottle
{
    public function __construct(
        #[Autowire(service: 'limiter.invitation_resend_per_invitee')]
        private RateLimiterFactoryInterface $perInviteeLimiter,
        #[Autowire(service: 'limiter.invitation_resend_per_actor_invitee')]
        private RateLimiterFactoryInterface $perActorInviteeLimiter,
        private RequestStack $requestStack,
        private ActorContextFactory $actorContext,
        private TenantContext $tenant,
        private InvitationRepository $invitations,
        #[Autowire(param: 'kernel.secret')]
        private string $secret,
    ) {
    }

    /**
     * @throws RateLimitExceeded when the caller's share, or the invitee's shared budget, is spent for the window
     */
    public function ensureWithinBudget(string $invitedUserId): void
    {
        $organizationId = $this->tenant->organizationId();
        $invitee = $this->invitations->pendingAddressShownBy($organizationId, $invitedUserId) ?? $invitedUserId;
        $this->spend(
            $this->perActorInviteeLimiter,
            $this->actorKeyOf($organizationId, $this->actorContext->current(), $invitee),
        );
        $this->spend($this->perInviteeLimiter, $this->keyOf($organizationId, $invitee));
    }

    public function keyOf(string $organizationId, #[SensitiveParameter] string $invitee): string
    {
        return $this->digestOf($organizationId, $invitee);
    }

    public function actorKeyOf(
        string $organizationId,
        ActorContext $actor,
        #[SensitiveParameter]
        string $invitee,
    ): string {
        return $this->digestOf($organizationId, $actor->type->value . ':' . ($actor->actorId ?? ''), $invitee);
    }

    private function digestOf(#[SensitiveParameter] string ...$parts): string
    {
        return \hash_hmac('sha256', \mb_strtolower(\implode('|', $parts)), $this->secret);
    }

    /**
     * @throws RateLimitExceeded
     */
    private function spend(RateLimiterFactoryInterface $limiter, string $key): void
    {
        $snapshot = RateLimitSnapshot::of($limiter->create($key)->consume(), $key);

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
