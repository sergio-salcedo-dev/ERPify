<?php

declare(strict_types=1);

namespace Erpify\Shared\Correlation\Infrastructure\Http;

use Erpify\Shared\Correlation\Infrastructure\ScopedCorrelationContext;
use Erpify\Shared\Http\Infrastructure\CorrelationIdListener;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Keeps a request's correlation id answerable through its terminate phase.
 *
 * `HttpKernel` pops the request from the stack before `kernel.terminate`, and work is done there on the
 * request's behalf: a mail deferred past the response, the report of a transaction the request leaked, an
 * error-tracker transaction being closed. Without this, each of those records would carry the id of the
 * process — which under FrankenPHP's worker mode is an id shared by whatever adjacent requests write
 * before and after their own stack.
 *
 * The scope opens right after {@see CorrelationIdListener} has minted the id and closes below every
 * other listener of `kernel.terminate`, so nothing that runs there sees it already closed.
 */
final readonly class RequestCorrelationScopeListener
{
    public const int REQUEST_PRIORITY = CorrelationIdListener::PRIORITY - 1;

    /**
     * Below every listener of the terminate phase that can write a record.
     */
    public const int TERMINATE_PRIORITY = -4096;

    public function __construct(private ScopedCorrelationContext $correlation)
    {
    }

    #[AsEventListener(event: KernelEvents::REQUEST, priority: self::REQUEST_PRIORITY)]
    public function onRequest(RequestEvent $event): void
    {
        if ($event->isMainRequest()) {
            $this->correlation->enterRequest();
        }
    }

    #[AsEventListener(event: KernelEvents::TERMINATE, priority: self::TERMINATE_PRIORITY)]
    public function onTerminateEnd(): void
    {
        $this->correlation->leaveRequest();
    }
}
