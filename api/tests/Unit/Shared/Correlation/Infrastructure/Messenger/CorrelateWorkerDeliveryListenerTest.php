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
    public function aMessageThatAlreadyCarriesItsIdIsNotStampedAgain(): void
    {
        $event = $this->received([new CorrelationIdStamp(self::PUBLISHED_UNDER)]);

        $this->listener->onReceived($event);

        $this->assertCount(1, $event->getEnvelope()->all(CorrelationIdStamp::class));
    }

    #[Test]
    public function anUnstampedMessageLeavesCarryingTheIdItRunsUnder(): void
    {
        $event = $this->received([]);

        $this->listener->onReceived($event);

        $this->assertSame(
            $this->context->current(),
            $event->getEnvelope()->last(CorrelationIdStamp::class)?->correlationId,
            'a delivery that fails before the bus stamps it would retry under another id',
        );
    }

    #[Test]
    public function aStampThatIsNotCanonicalIsSupersededByTheIdTheDeliveryRunsUnder(): void
    {
        $event = $this->received([new CorrelationIdStamp('chosen-by-hand')]);

        $this->listener->onReceived($event);

        $current = $this->context->current();
        $this->assertTrue(CorrelationIdListener::isCanonical($current));
        $this->assertSame($current, $event->getEnvelope()->last(CorrelationIdStamp::class)?->correlationId);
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

        $this->listener->onRunning();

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
