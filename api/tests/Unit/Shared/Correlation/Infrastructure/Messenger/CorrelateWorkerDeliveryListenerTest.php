<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Correlation\Infrastructure\Messenger;

use Erpify\Shared\Correlation\Infrastructure\Messenger\CorrelateWorkerDeliveryListener;
use Erpify\Shared\Correlation\Infrastructure\Messenger\CorrelationIdStamp;
use Erpify\Shared\Correlation\Infrastructure\ScopedCorrelationContext;
use Erpify\Shared\Http\Infrastructure\CorrelationIdListener;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Worker;

/**
 * @internal
 */
#[CoversClass(CorrelateWorkerDeliveryListener::class)]
final class CorrelateWorkerDeliveryListenerTest extends TestCase
{
    private const string PUBLISHED_UNDER = '019877c2-2a4b-7c9d-9e3f-2b3c4d5e6f7a';

    private ScopedCorrelationContext $context;

    private CorrelateWorkerDeliveryListener $listener;

    protected function setUp(): void
    {
        $this->context = new ScopedCorrelationContext(new RequestStack());
        $this->listener = new CorrelateWorkerDeliveryListener($this->context);
    }

    #[Test]
    public function receivingAStampedMessageOpensItsScope(): void
    {
        $this->listener->onReceived($this->received([new CorrelationIdStamp(self::PUBLISHED_UNDER)]));

        $this->assertSame(self::PUBLISHED_UNDER, $this->context->current());
    }

    #[Test]
    public function receivingAnUnstampedMessageOpensAScopeOfItsOwn(): void
    {
        $ofProcess = $this->context->current();

        $this->listener->onReceived($this->received([]));

        $this->assertTrue(CorrelationIdListener::isCanonical($this->context->current()));
        $this->assertNotSame($ofProcess, $this->context->current());
    }

    #[Test]
    public function theNextUnstampedMessageDoesNotInheritThePreviousOnesId(): void
    {
        $this->listener->onReceived($this->received([new CorrelationIdStamp(self::PUBLISHED_UNDER)]));
        $this->listener->onReceived($this->received([]));

        $this->assertNotSame(self::PUBLISHED_UNDER, $this->context->current());
    }

    #[Test]
    public function theWorkerMovingOnClosesTheScope(): void
    {
        $ofProcess = $this->context->current();
        $this->listener->onReceived($this->received([new CorrelationIdStamp(self::PUBLISHED_UNDER)]));

        $this->listener->onRunning(new WorkerRunningEvent(new Worker([], new MessageBus()), false));

        $this->assertSame($ofProcess, $this->context->current());
    }

    /**
     * @param list<CorrelationIdStamp> $stamps
     */
    private function received(array $stamps): WorkerMessageReceivedEvent
    {
        return new WorkerMessageReceivedEvent(new Envelope(new stdClass(), $stamps), 'async');
    }
}
