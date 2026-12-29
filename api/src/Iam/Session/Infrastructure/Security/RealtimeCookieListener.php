<?php

declare(strict_types=1);

namespace Erpify\Iam\Session\Infrastructure\Security;

use Erpify\Iam\Session\Domain\Exception\SessionNoLongerActive;
use Erpify\Shared\Realtime\Infrastructure\RealtimeSubscription;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * The realtime cookie of whoever used this browser before goes when somebody signs in, and when the session it was
 * issued under is refused. Signing out clears it in its own response.
 */
final readonly class RealtimeCookieListener
{
    /** Ahead of the error responder, which ends the event by answering it. */
    private const int BEFORE_THE_ANSWER = 32;

    public function __construct(private RealtimeSubscription $subscription)
    {
    }

    #[AsEventListener]
    public function onSignIn(LoginSuccessEvent $event): void
    {
        $this->subscription->end($event->getRequest());
    }

    #[AsEventListener(priority: self::BEFORE_THE_ANSWER)]
    public function onRefusedSession(ExceptionEvent $event): void
    {
        if ($event->getThrowable() instanceof SessionNoLongerActive) {
            $this->subscription->end($event->getRequest());
        }
    }
}
