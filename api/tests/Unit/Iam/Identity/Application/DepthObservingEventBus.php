<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Erpify\Shared\Event\Domain\DomainEvent;
use Erpify\Shared\Event\Domain\EventBus;
use Override;

/**
 * Spy {@see EventBus} that records, beside every published event, how deeply nested the transaction was at that moment,
 * so a test can assert an event was published INSIDE the unit of work a use case opened rather than after it.
 *
 * @internal
 */
final class DepthObservingEventBus implements EventBus
{
    /** @var list<DomainEvent> */
    public array $published = [];

    /** @var list<int> */
    public array $depths = [];

    public function __construct(private readonly DepthRecordingTransactionManager $transactions)
    {
    }

    #[Override]
    public function publish(DomainEvent ...$events): void
    {
        foreach ($events as $event) {
            $this->published[] = $event;
            $this->depths[] = $this->transactions->depth;
        }
    }
}
