<?php

declare(strict_types=1);

namespace Erpify\Iam\Session\Infrastructure\Security;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * A request that is refused for want of a session says nothing about the browser's cookie.
 *
 * A change of organization, of password or of second factor replaces the session, and a browser sends requests side by
 * side: the ones that left with the old cookie wait for that session and are answered after the replacement. Their 401
 * carried a cookie too, a deletion or the id of a session that opens nothing, and the browser, which knows the cookie
 * only by its name, put it over the good one and was signed out.
 *
 * The cookie it keeps is of no use to anybody: the session behind it was destroyed by the refusal, and PHP takes no id
 * it did not issue (`session.use_strict_mode`). The next sign-in replaces it.
 *
 * It runs after the listener of the framework that writes the cookie, at -1000.
 */
#[AsEventListener(event: KernelEvents::RESPONSE, priority: self::PRIORITY)]
final readonly class RefusalKeepsTheBrowsersCookie
{
    public const int PRIORITY = -1001;

    public function __invoke(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $response = $event->getResponse();

        if (
            !$event->isMainRequest()
            || Response::HTTP_UNAUTHORIZED !== $response->getStatusCode()
            || !$request->hasSession()
        ) {
            return;
        }

        $name = $request->getSession()->getName();

        foreach ($response->headers->getCookies() as $cookie) {
            if ($name === $cookie->getName()) {
                $response->headers->removeCookie($name, $cookie->getPath(), $cookie->getDomain());
            }
        }
    }
}
