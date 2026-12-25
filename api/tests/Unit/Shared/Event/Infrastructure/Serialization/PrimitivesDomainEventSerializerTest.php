<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Event\Infrastructure\Serialization;

use Erpify\Shared\Event\Domain\DomainEvent;
use Erpify\Shared\Event\Infrastructure\Serialization\PrimitivesDomainEventSerializer;
use Erpify\Shared\Images\Domain\Event\ImageDeletionRequested;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Correlation\FixedCorrelationContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(PrimitivesDomainEventSerializer::class)]
final class PrimitivesDomainEventSerializerTest extends TestCase
{
    #[Test]
    public function itMapsTheEventPayloadAndRecordsTheCorrelationIdItWasPublishedUnder(): void
    {
        $event = $this->createStub(DomainEvent::class);
        $event->method('toPrimitives')->willReturn(['name' => 'Acme', 'shortName' => 'ACME']);

        $envelope = (new PrimitivesDomainEventSerializer(new FixedCorrelationContext()))->serialize($event);

        $this->assertSame([
            'payload' => ['name' => 'Acme', 'shortName' => 'ACME'],
            'metadata' => ['correlation_id' => FixedCorrelationContext::ID],
        ], $envelope);
    }

    #[Test]
    public function anEventDeclaredUncorrelatedIsStoredWithoutTheIdOfItsRequest(): void
    {
        $envelope = (new PrimitivesDomainEventSerializer(new FixedCorrelationContext()))
            ->serialize(new ImageDeletionRequested(Uuid::generate()))
        ;

        $this->assertSame(['payload' => [], 'metadata' => []], $envelope);
    }
}
