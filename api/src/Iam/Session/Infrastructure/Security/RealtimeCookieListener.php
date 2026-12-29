<?php

declare(strict_types=1);

namespace Erpify\Iam\Session\Infrastructure\Security;

use Erpify\Iam\Session\Domain\Exception\SessionEvictedBeforeRevocation;
use Erpify\Shared\Realtime\Infrastructure\RealtimeSubscription;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\Security\Http\Event\TokenDeauthenticatedEvent;

/**
 * Takes the realtime cookie away from a browser whose session ended, in the response to the request that ended it.
 *
 * A request that set out to change the session does ({@see SessionCookieLeavesOnPurpose}), and so does a refusal of one
 * that had ended. An answer that merely arrives late, to a request the session was replaced under, does not: the
 * browser may hold the cookie of the new one by then. Such a refusal cannot be told from any other, and costs the page
 * one more request: it asks for the cookie again when the hub refuses it. Two endings leave the native session in place
 * and are listened to by name: the firewall dropping an identity that changed or is gone, and a registry session
 * evicted by another request.
 */
final readonly class RealtimeCookieListener
{
    /** Ahead of the library's subscriber, which puts the cookie on the response. */
    private const int BEFORE_THE_COOKIE_IS_WRITTEN = 32;

    /** Ahead of the error responder, which ends the event by answering it. */
    private const int BEFORE_THE_ANSWER = 32;

    public function __construct(private RealtimeSubscription $subscription)
    {
    }

    #[AsEventListener(priority: self::BEFORE_THE_COOKIE_IS_WRITTEN)]
    public function onResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();

        if (!$event->isMainRequest() || !$request->hasSession(true)) {
            return;
        }

        if (SessionCookieLeavesOnPurpose::isDeclared($request) || $this->isARefusalOfAnEndedSession($event)) {
            $this->subscription->end($request);
        }
    }

    private function isARefusalOfAnEndedSession(ResponseEvent $event): bool
    {
        $session = $event->getRequest()->getSession();

        return Response::HTTP_UNAUTHORIZED === $event->getResponse()->getStatusCode()
            && $session->isStarted()
            && $event->getRequest()->cookies->get($session->getName()) !== $session->getId();
    }

    #[AsEventListener]
    public function onIdentityDropped(TokenDeauthenticatedEvent $event): void
    {
        $this->subscription->end($event->getRequest());
    }

    #[AsEventListener(priority: self::BEFORE_THE_ANSWER)]
    public function onEviction(ExceptionEvent $event): void
    {
        if ($event->getThrowable() instanceof SessionEvictedBeforeRevocation) {
            $this->subscription->end($event->getRequest());
        }
    }
}
