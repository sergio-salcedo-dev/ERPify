<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\ErrorContract\Infrastructure\Http\EventListener\Fixtures;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Test-only witness of the `kernel.exception` events of a request, so a case can hand one to a consumer whose own
 * listener this environment does not register, such as the error tracker's.
 *
 * @internal
 */
final class RaisedExceptionEvents
{
    /** @var list<ExceptionEvent> */
    private array $events = [];

    #[AsEventListener(event: KernelEvents::EXCEPTION, priority: 1024)]
    public function onException(ExceptionEvent $event): void
    {
        $this->events[] = $event;
    }

    /**
     * @return list<ExceptionEvent>
     */
    public function all(): array
    {
        return $this->events;
    }
}
