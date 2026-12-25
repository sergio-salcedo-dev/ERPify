<?php

declare(strict_types=1);

namespace Erpify\Shared\Event\Infrastructure\Serialization;

use Erpify\Shared\Correlation\Application\CorrelationContext;
use Erpify\Shared\Event\Application\DomainEventSerializer;
use Erpify\Shared\Event\Domain\DomainEvent;
use Erpify\Shared\Event\Domain\StoredUncorrelated;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * {@link DomainEventSerializer} that maps the event's own {@see DomainEvent::toPrimitives()} to the
 * `payload` column, and writes into `metadata` the correlation id of the unit of work that published it —
 * the request's, or the id of the delivery a handler published it from — so a row of the log can be joined
 * to the `audit_log` rows and the log records of what caused it. An event
 * that declares {@see StoredUncorrelated} gets none. Causation and actor stay reserved.
 */
#[AsAlias(DomainEventSerializer::class)]
final readonly class PrimitivesDomainEventSerializer implements DomainEventSerializer
{
    public const string CORRELATION_ID = 'correlation_id';

    public function __construct(private CorrelationContext $correlation)
    {
    }

    #[Override]
    public function serialize(DomainEvent $event): array
    {
        return [
            'payload' => $event->toPrimitives(),
            'metadata' => $event instanceof StoredUncorrelated
                ? []
                : [self::CORRELATION_ID => $this->correlation->current()],
        ];
    }
}
