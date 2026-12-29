<?php

declare(strict_types=1);

namespace Erpify\Iam\Session\Infrastructure\Security;

use Erpify\Shared\Correlation\Infrastructure\Http\RequestCorrelationScopeListener;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Puts the organization of the admitted session in context for the length of a request.
 *
 * The one source is the session row {@see SessionAdmissionGate} loaded and admitted, so the organization is the
 * server's own record of the sign-in: nothing in the path, the query, the body or a header is read. It runs
 * right after the gate, so a successful login already has it: the firewall minted the session before the gate
 * looked. What has none is everything before the gate, a request it did not admit (anonymous, a failed login,
 * outside `/api`), a sign-in a controller performs, whose session comes too late, and the
 * routes of {@see PreIdentityRoutes}, whatever session their request comes with.
 *
 * It closes at the end of `kernel.terminate`, where work is still done on the request's behalf, and just
 * before the correlation scope does.
 */
final readonly class AdmittedTenantListener
{
    public const int REQUEST_PRIORITY = SessionAdmissionGate::PRIORITY - 1;

    public const int TERMINATE_PRIORITY = RequestCorrelationScopeListener::TERMINATE_PRIORITY + 1;

    public function __construct(private ScopedTenantContext $tenant)
    {
    }

    #[AsEventListener(event: KernelEvents::REQUEST, priority: self::REQUEST_PRIORITY)]
    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();

        $this->tenant->enter(
            \in_array($request->attributes->get('_route'), PreIdentityRoutes::NAMES, true)
                ? null
                : SessionAdmissionGate::admittedSession($request)?->organizationId(),
        );
    }

    #[AsEventListener(event: KernelEvents::TERMINATE, priority: self::TERMINATE_PRIORITY)]
    public function onTerminate(): void
    {
        $this->tenant->leave();
    }
}
