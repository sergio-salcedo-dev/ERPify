<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Correlation\Fixtures;

use Erpify\Shared\Correlation\Application\CorrelationContext;
use Erpify\Shared\Correlation\Infrastructure\Http\RequestCorrelationScopeListener;
use Erpify\Shared\ErrorContract\Infrastructure\Http\EventListener\ExceptionResponder;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Records what the correlation context answers at two points of a request no test can reach from outside
 * the kernel: just before the error responder builds a problem body, and at the very end of the terminate
 * phase, where the request has already left the stack. It is what any record written at those points —
 * a log line, an audit row — would have carried.
 *
 * Registered in the test container only. It deliberately survives the kernel's service reset, which runs
 * between the requests a case compares.
 *
 * @internal
 */
final class RequestPhaseCorrelationProbe
{
    /**
     * Just above the listener that closes the request's scope, so below everything else in the phase.
     */
    private const int TERMINATE_PRIORITY = RequestCorrelationScopeListener::TERMINATE_PRIORITY + 1;

    /**
     * @var list<string>
     */
    public array $atException = [];

    /**
     * @var list<array{correlationId: string, requestOnStack: bool}>
     */
    public array $atTerminate = [];

    public function __construct(
        private readonly CorrelationContext $correlation,
        private readonly RequestStack $requestStack,
    ) {
    }

    #[AsEventListener(event: KernelEvents::EXCEPTION, priority: ExceptionResponder::PRIORITY + 1)]
    public function onException(): void
    {
        $this->atException[] = $this->correlation->current();
    }

    #[AsEventListener(event: KernelEvents::TERMINATE, priority: self::TERMINATE_PRIORITY)]
    public function onTerminate(): void
    {
        $this->atTerminate[] = [
            'correlationId' => $this->correlation->current(),
            'requestOnStack' => $this->requestStack->getMainRequest() instanceof Request,
        ];
    }
}
