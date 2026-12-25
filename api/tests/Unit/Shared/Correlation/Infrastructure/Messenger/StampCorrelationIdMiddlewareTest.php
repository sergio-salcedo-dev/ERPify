<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Correlation\Infrastructure\Messenger;

use Erpify\Shared\Correlation\Infrastructure\Messenger\CorrelationIdStamp;
use Erpify\Shared\Correlation\Infrastructure\Messenger\StampCorrelationIdMiddleware;
use Erpify\Tests\Double\Correlation\FixedCorrelationContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * @internal
 */
#[CoversClass(StampCorrelationIdMiddleware::class)]
#[CoversClass(CorrelationIdStamp::class)]
final class StampCorrelationIdMiddlewareTest extends TestCase
{
    private const string PUBLISHED_UNDER = '019877c2-2a4b-7c9d-9e3f-2b3c4d5e6f7a';

    #[Test]
    public function aNewEnvelopeIsStampedWithTheCurrentId(): void
    {
        $envelope = $this->busIn(FixedCorrelationContext::ID)->dispatch(new stdClass());

        $this->assertSame([FixedCorrelationContext::ID], $this->idsOn($envelope));
    }

    #[Test]
    public function anEnvelopeThatAlreadyCarriesAnIdKeepsIt(): void
    {
        $delivered = new Envelope(new stdClass(), [
            new CorrelationIdStamp(self::PUBLISHED_UNDER),
            new ReceivedStamp('async'),
        ]);

        $envelope = $this->busIn(FixedCorrelationContext::ID)->dispatch($delivered);

        $this->assertSame(
            [self::PUBLISHED_UNDER],
            $this->idsOn($envelope),
            'a delivery, a retry and a message back from the failure queue keep the id they were published under',
        );
    }

    #[Test]
    public function theStampSurvivesTheSerializationAPersistedTransportApplies(): void
    {
        $stamp = \unserialize(\serialize(new CorrelationIdStamp(self::PUBLISHED_UNDER)));

        $this->assertInstanceOf(CorrelationIdStamp::class, $stamp);
        $this->assertSame(self::PUBLISHED_UNDER, $stamp->correlationId);
    }

    private function busIn(string $correlationId): MessageBus
    {
        return new MessageBus([new StampCorrelationIdMiddleware(new FixedCorrelationContext($correlationId))]);
    }

    /**
     * @return list<string>
     */
    private function idsOn(Envelope $envelope): array
    {
        return \array_map(
            static fn (CorrelationIdStamp $stamp): string => $stamp->correlationId,
            $envelope->all(CorrelationIdStamp::class),
        );
    }
}
