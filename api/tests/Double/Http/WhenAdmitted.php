<?php

declare(strict_types=1);

namespace Erpify\Tests\Double\Http;

use Closure;
use Symfony\Component\HttpKernel\Event\ControllerEvent;

/**
 * Does something once, after the next request was admitted and before its controller runs: what another person or
 * another tab does meanwhile. A service of the test container, because the compiled dispatcher takes no listener added
 * at runtime.
 */
final class WhenAdmitted
{
    private ?Closure $meanwhile = null;

    public function __invoke(ControllerEvent $event): void
    {
        if (!$event->isMainRequest() || !$this->meanwhile instanceof Closure) {
            return;
        }

        $act = $this->meanwhile;
        $this->meanwhile = null;
        $act();
    }

    /**
     * @param Closure(): void $act
     */
    public function meanwhile(Closure $act): void
    {
        $this->meanwhile = $act;
    }
}
