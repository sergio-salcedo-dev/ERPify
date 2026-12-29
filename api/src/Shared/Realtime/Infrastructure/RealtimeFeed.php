<?php

declare(strict_types=1);

namespace Erpify\Shared\Realtime\Infrastructure;

use Erpify\Shared\Realtime\Domain\RealtimeTopic;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * The realtime topics of one module and the permission it takes to receive them. {@see RealtimeSubscription} collects
 * every implementation.
 */
#[AutoconfigureTag]
interface RealtimeFeed
{
    public function permission(): string;

    /** @return non-empty-list<RealtimeTopic> */
    public function topics(): array;
}
