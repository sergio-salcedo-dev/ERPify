<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Security;

use Erpify\Shared\Realtime\Infrastructure\RealtimeSubscription;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Takes the realtime cookie away from somebody who lost a role it was given for, in the answer to their next request.
 *
 * A change of roles revokes every session of the person, and the answer that ends one takes the cookie with it. That
 * revoke is best-effort, so this is what remains when it failed: a live session, and a hub that accepts the cookie
 * without asking what its holder may read today. It runs on the response, so a request that renews the cookie has
 * already renewed it for the roles there are, and only where a membership is bound: anywhere else nobody holds a
 * permission, and that says nothing of the person.
 */
#[AsEventListener(event: KernelEvents::RESPONSE, priority: self::BEFORE_THE_COOKIE_IS_WRITTEN)]
final readonly class NarrowedRealtimeCookieListener
{
    /** Ahead of the library's subscriber, which puts the cookie on the response. */
    private const int BEFORE_THE_COOKIE_IS_WRITTEN = 32;

    public function __construct(private RealtimeSubscription $subscription)
    {
    }

    public function __invoke(ResponseEvent $event): void
    {
        if ($event->isMainRequest() && ActiveMembership::isBoundTo($event->getRequest())) {
            $this->subscription->endIfNarrowed($event->getRequest());
        }
    }
}
