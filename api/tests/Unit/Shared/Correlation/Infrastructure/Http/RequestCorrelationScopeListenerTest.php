<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Correlation\Infrastructure\Http;

use Erpify\Shared\Correlation\Infrastructure\Http\RequestCorrelationScopeListener;
use Erpify\Shared\Correlation\Infrastructure\ScopedCorrelationContext;
use Erpify\Shared\Http\Infrastructure\CorrelationIdListener;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * @internal
 */
#[CoversClass(RequestCorrelationScopeListener::class)]
final class RequestCorrelationScopeListenerTest extends TestCase
{
    private const string REQUEST_ID = '019877c2-1f3a-7b8c-8d2e-1a2b3c4d5e6f';

    private RequestStack $stack;

    private ScopedCorrelationContext $context;

    private RequestCorrelationScopeListener $listener;

    protected function setUp(): void
    {
        $this->stack = new RequestStack();
        $this->context = new ScopedCorrelationContext($this->stack);
        $this->listener = new RequestCorrelationScopeListener($this->context);
    }

    #[Test]
    public function theRequestsIdIsAnsweredThroughItsTerminatePhaseAndNotAfter(): void
    {
        $request = $this->requestCarrying(self::REQUEST_ID);
        $this->stack->push($request);
        $this->listener->onRequest($this->event($request, HttpKernelInterface::MAIN_REQUEST));
        $this->stack->pop();

        $this->assertSame(self::REQUEST_ID, $this->context->current());

        $this->listener->onTerminateEnd();

        $this->assertNotSame(self::REQUEST_ID, $this->context->current());
    }

    #[Test]
    public function aSubRequestDoesNotReplaceWhatItsMainRequestOpened(): void
    {
        $main = $this->requestCarrying(self::REQUEST_ID);
        $this->stack->push($main);
        $this->listener->onRequest($this->event($main, HttpKernelInterface::MAIN_REQUEST));
        $sub = new Request();
        $this->stack->push($sub);
        // Were the sub-request to open the scope again, it would re-read the main request and find this.
        $main->attributes->set(CorrelationIdListener::ATTRIBUTE_KEY, 'tampered-with-since');

        $this->listener->onRequest($this->event($sub, HttpKernelInterface::SUB_REQUEST));
        $this->stack->pop();
        $this->stack->pop();

        $this->assertSame(self::REQUEST_ID, $this->context->current());
    }

    private function requestCarrying(string $correlationId): Request
    {
        $request = new Request();
        $request->attributes->set(CorrelationIdListener::ATTRIBUTE_KEY, $correlationId);

        return $request;
    }

    private function event(Request $request, int $type): RequestEvent
    {
        return new RequestEvent($this->createStub(HttpKernelInterface::class), $request, $type);
    }
}
