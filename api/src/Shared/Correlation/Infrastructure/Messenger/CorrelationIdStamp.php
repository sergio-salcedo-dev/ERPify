<?php

declare(strict_types=1);

namespace Erpify\Shared\Correlation\Infrastructure\Messenger;

use Symfony\Component\Messenger\Stamp\StampInterface;

/**
 * The correlation id of the unit of work that published a message, carried on its envelope across the
 * transport, every retry and the failure queue.
 *
 * It is serialised into `messenger_messages`, a table no erasure path reaches, and that is why it holds
 * this one value and nothing else: a server-minted UUIDv7 that names an act, not a person.
 */
final readonly class CorrelationIdStamp implements StampInterface
{
    public function __construct(public string $correlationId)
    {
    }
}
