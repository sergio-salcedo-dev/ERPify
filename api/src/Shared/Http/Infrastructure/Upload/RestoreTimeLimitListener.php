<?php

declare(strict_types=1);

namespace Erpify\Shared\Http\Infrastructure\Upload;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Starts every request under the configured time limit. `set_time_limit()` changes a setting of the thread, and a
 * worker thread keeps it for every request it serves afterwards, so a limit armed for one transfer would become
 * everybody's. Undone here, at the start of the next request, because it holds for whatever armed it and however that
 * request ended; first of the request listeners, so none of them runs under another request's limit.
 */
final readonly class RestoreTimeLimitListener
{
    public const int PRIORITY = 8_192;

    public function __construct(private RequestTimeLimit $timeLimit)
    {
    }

    #[AsEventListener(event: KernelEvents::REQUEST, priority: self::PRIORITY)]
    public function onRequest(RequestEvent $event): void
    {
        if ($event->isMainRequest()) {
            $this->timeLimit->restore();
        }
    }
}
