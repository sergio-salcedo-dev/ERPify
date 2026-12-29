<?php

declare(strict_types=1);

namespace Erpify\Iam\Session\Infrastructure\Security;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * To a browser that has a session cookie, another one, or its deletion, is sent only in the answer of a request that
 * set out to change the session: a sign-in and every credential change that signs the device in again, a change of
 * organization and a sign-out.
 *
 * A browser sends requests side by side, and knows the cookie only by its name. One that left with the old cookie and
 * is answered after the session was replaced finds nothing behind it, whatever its status is going to be: a refusal, a
 * public route, or an upload that let go of the session while it read. The framework then starts an empty session, or
 * writes the token into a new one, and sends that cookie, or a deletion. It would land on top of the good one.
 *
 * The cookie the browser keeps opens nothing if its session is gone: PHP takes no id it did not issue
 * (`session.use_strict_mode`). The next sign-in replaces it. A browser that came with none is given the one it is
 * given.
 *
 * It runs after the listener of the framework that writes the cookie, at -1000.
 */
final readonly class SessionCookieLeavesOnPurpose
{
    public const int PRIORITY = -1001;

    /** Ahead of whoever may refuse the sign-in: withheld, it has ended the session that was there. */
    private const int BEFORE_THE_SIGN_IN_IS_DECIDED = 1024;

    private const string ON_PURPOSE = '_iam_session_changed_on_purpose';

    public static function declare(Request $request): void
    {
        $request->attributes->set(self::ON_PURPOSE, true);
    }

    public static function isDeclared(Request $request): bool
    {
        return $request->attributes->getBoolean(self::ON_PURPOSE);
    }

    #[AsEventListener(priority: self::BEFORE_THE_SIGN_IN_IS_DECIDED)]
    public function onSignIn(LoginSuccessEvent $event): void
    {
        self::declare($event->getRequest());
    }

    #[AsEventListener(event: KernelEvents::RESPONSE, priority: self::PRIORITY)]
    public function onResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();

        if (!$event->isMainRequest() || !$request->hasSession() || self::isDeclared($request)) {
            return;
        }

        $name = $request->getSession()->getName();

        if (!$request->cookies->has($name)) {
            return;
        }

        $headers = $event->getResponse()->headers;

        foreach ($headers->getCookies() as $cookie) {
            if ($name === $cookie->getName()) {
                $headers->removeCookie($name, $cookie->getPath(), $cookie->getDomain());
            }
        }
    }
}
