<?php

declare(strict_types=1);

namespace Erpify\Shared\Tenancy\Infrastructure\Messenger;

use Symfony\Component\Messenger\Stamp\StampInterface;

/**
 * The organization a message was published under, carried on its envelope across the transport, every retry
 * and the failure queue.
 *
 * It is serialised into `messenger_messages`, a table no erasure path reaches, which is why it holds this one
 * value: an organization id names a company and never a person.
 */
final readonly class TenantStamp implements StampInterface
{
    public function __construct(public string $organizationId)
    {
    }
}
