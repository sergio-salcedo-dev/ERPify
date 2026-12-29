<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Event\Fixtures;

use Closure;
use Erpify\Shared\Event\Application\EventStore;
use Erpify\Shared\Event\Domain\DomainEvent;
use LogicException;
use Override;

/**
 * The events of the store of today, of which a projection is handed only those another statement showed.
 *
 * @internal test support
 */
final readonly class EventStoreShownInPart implements EventStore
{
    /**
     * @param Closure(int, list<string>, int): list<mixed> $shown the ids of the events of a page
     */
    public function __construct(private EventStore $current, private Closure $shown)
    {
    }

    #[Override]
    public function append(DomainEvent $event): void
    {
        throw new LogicException('A projection appends nothing.');
    }

    #[Override]
    public function stream(int $afterSequence, array $eventNames, int $limit): iterable
    {
        $shown = ($this->shown)($afterSequence, $eventNames, $limit);

        foreach ($this->current->stream($afterSequence, $eventNames, $limit) as $event) {
            if (\in_array($event->eventId, $shown, true)) {
                yield $event;
            }
        }
    }
}
