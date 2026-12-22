<?php

declare(strict_types=1);

namespace Erpify\Shared\Http\Infrastructure;

use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Turns an interrupted request body ({@see InterruptedRequestBody}) into a client error before anything reports it.
 *
 * Any read of the body made inside the kernel can meet one, and unclassified each is an `unhandled-exception`: a
 * CRITICAL record that flushes the buffered log, and a Sentry event, for a client that hung up.
 *
 * The wire answer is not decided here: FrankenPHP replaces the response of such a request with its own bare 400, 408 or
 * 413, whatever the application returns. A body that stalls until the server stops waiting is a 408 on the wire and
 * raises the same exception as one that ends short, so the application records both as a 400.
 */
#[AsEventListener(event: KernelEvents::EXCEPTION, priority: self::PRIORITY)]
final readonly class InterruptedRequestBodyListener
{
    /** Above Sentry's own exception listener (128), which would otherwise report the unclassified throwable. */
    public const int PRIORITY = 256;

    public function __invoke(ExceptionEvent $event): void
    {
        $classified = InterruptedRequestBody::classify($event->getThrowable());

        if ($classified instanceof DomainException) {
            $event->setThrowable($classified);
        }
    }
}
