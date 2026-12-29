<?php

declare(strict_types=1);

namespace Erpify\Shared\Realtime\Application;

use Erpify\Shared\Realtime\Domain\RealtimeTopic;

/**
 * Tells the open pages of one organization that something of it changed.
 *
 * A message belongs to one organization, whatever its topics are, and only a subscriber authorized for that
 * organization receives it. The organization comes from what is being told, an event, and never from whoever the unit
 * of work acts for.
 */
interface RealtimePublisher
{
    /**
     * @param non-empty-list<RealtimeTopic> $topics  each one a record or a collection, never a template
     * @param array<string, mixed>          $payload
     */
    public function publish(string $organizationId, array $topics, array $payload): void;
}
