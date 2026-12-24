<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Http;

use Erpify\Iam\Identity\Domain\Exception\AvatarOwnerOnly;
use Erpify\Shared\Audit\Infrastructure\Http\RequestBoundarySecurityAudit;
use Erpify\Shared\Http\Infrastructure\ApiRequestMatcher;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Records every refused avatar write — a `PUT` or `DELETE` aimed at an id that is not the caller's — as a
 * `security` audit entry. The refusal is a 403 raised before anything is looked up, so it writes no row of its own;
 * {@see AvatarOwnerOnly} carries no `AccessDeniedException` in its chain, so the sibling
 * {@see \Erpify\Shared\Audit\Infrastructure\Http\EventListener\AccessDeniedAuditListener} skips it; and the generic
 * hook records successful reads only. A session trying other people's avatars is what an operator needs to see.
 *
 * **Resource-less, and the target is in the row nowhere.** The id in the path is unverified input: the refusal
 * precedes its syntax check and every lookup, and must, or the 403 would tell a stranger whether the target exists.
 * Named as a `UserAvatar` resource it would sit on the `audit_log.resource_id` person axis, where
 * {@see \Erpify\Iam\Identity\Application\ReconcileErasedSubjectReferences} reports every id no live identity backs:
 * any session could then mint a standing divergence per request with a random id, and a refusal aimed at a person
 * already erased would put their id back in the trail after the erasure that removed it. `metadata` is no place for
 * it either, since no erasure rewrites that column. So the row says who tried and on which route, and sits on the
 * actor axis alone, which the caller's own erasure anonymises with every other row they authored.
 *
 * **Every refusal, a malformed id included.** What the row states — this session asked to write an avatar that is
 * not its own — is true of both, and telling them apart would have this listener parse the path it must not copy.
 *
 * `metadata` holds the route NAME, which tells a set from a removal and is a constant of the application, never the
 * path.
 *
 * The write is only meaningful behind a budget: a synchronous row per attempt on a route any session reaches is a
 * write amplifier. Both raisers spend the caller's write budget on the route before raising
 * ({@see \Erpify\Iam\Identity\Infrastructure\Controller\UserAvatarPutController}), so a caller over budget is
 * answered 429 by the throttle and never reaches this listener.
 *
 * It hooks `kernel.exception` above the Problem Details responder, reads only and never sets a response, for the
 * reasons {@see SelfTargetedActRefusalAuditListener} gives; the write goes through
 * {@see RequestBoundarySecurityAudit}, which commits it in autocommit before the 403 is built, refuses inside a
 * leaked transaction, and turns a failed write into a Problem Details 5xx rather than an unrecorded refusal.
 */
final readonly class AvatarWriteRefusalAuditListener
{
    public const int PRIORITY = 32;

    private const string ACTION = 'USER_AVATAR_WRITE_REFUSED';

    public function __construct(
        private RequestBoundarySecurityAudit $securityAudit,
        private ApiRequestMatcher $apiRequestMatcher,
    ) {
    }

    #[AsEventListener(event: KernelEvents::EXCEPTION, priority: self::PRIORITY)]
    public function onException(ExceptionEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();

        if (!$this->apiRequestMatcher->matches($request)) {
            return;
        }

        if (!$event->getThrowable() instanceof AvatarOwnerOnly) {
            return;
        }

        $this->securityAudit->recordOnException($event, self::ACTION, ['route' => $this->routeOf($request)]);
    }

    private function routeOf(Request $request): ?string
    {
        $route = $request->attributes->get('_route');

        return \is_string($route) ? $route : null;
    }
}
