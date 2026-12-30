<?php

declare(strict_types=1);

namespace Erpify\Shared\Event\Application;

use Erpify\Shared\Event\Domain\DomainEvent;
use Erpify\Shared\Event\Domain\Exception\CorruptEventStoreRow;
use Erpify\Shared\Persistence\Application\TransactionManager;
use InvalidArgumentException;
use Throwable;

/**
 * Drives projection catch-up over the event log by `sequence`, governed by a checkpoint. The same mechanism serves the
 * live trigger ({@see catchUpSubscribersOf()} after each delivered event), the tick ({@see catchUpWhatIsFree()}) and
 * the rebuild (CLI: {@see rebuild()} resets the read model and the checkpoint to 0 and replays).
 *
 * Each run is one transaction per projector, owned at the orchestration boundary through the {@see TransactionManager}
 * port like the write-side use cases: the checkpoint row is locked `FOR UPDATE`, the read-model writes and the
 * checkpoint advance commit together, so a `sequence` is never applied twice nor out of order, and a failure part-way
 * leaves the projectors that already advanced advanced.
 *
 * **That holds only when this runner is the outermost boundary** — the worker consuming a transport. Reached inside the
 * transaction of a use case, every boundary here is a savepoint of the caller's: the checkpoint stays locked until the
 * caller ends, and a record no projector can read aborts what the caller was doing. That is why a projector may only
 * subscribe to an event that is routed to a transport.
 */
final readonly class ProjectionRunner
{
    /**
     * Rows per stream page. Caught up in a loop until drained, so a backlog larger than this is still
     * fully applied within the run's single transaction.
     */
    private const int BATCH = 500;

    /**
     * @param iterable<Projector> $projectors
     */
    public function __construct(
        private EventStore $eventStore,
        private DomainEventDeserializer $deserializer,
        private ProjectionCheckpointStore $checkpointStore,
        private TransactionManager $transactionManager,
        private iterable $projectors,
    ) {
    }

    public function catchUp(string $name): void
    {
        $projector = $this->projector($name);

        $this->transactionManager->transactional(function () use ($projector, $name): void {
            $checkpoint = $this->checkpointStore->lockAndRead($name);
            $this->project($projector, $name, $checkpoint);
        });
    }

    /**
     * The projectors that consume the event, each in its own checkpoint transaction. Which they are is known before any
     * checkpoint is touched, so an event nobody projects costs nothing, waits for nobody and fails for nobody's record.
     * What a projector is still owed from other events is brought forward by {@see catchUpWhatIsFree()}.
     */
    public function catchUpSubscribersOf(string $eventName): void
    {
        foreach ($this->projectors as $projector) {
            if (\in_array($eventName, $projector->subscribedTo(), true)) {
                $this->catchUp($projector->name());
            }
        }
    }

    /**
     * Every projector, for a caller that has no event of its own to project and must not wait: a projection some
     * transaction holds is left for the next call.
     */
    public function catchUpWhatIsFree(): void
    {
        foreach ($this->projectors as $projector) {
            $this->transactionManager->transactional(function () use ($projector): void {
                $checkpoint = $this->checkpointStore->lockAndReadIfFree($projector->name());

                if (null !== $checkpoint) {
                    $this->project($projector, $projector->name(), $checkpoint);
                }
            });
        }
    }

    public function rebuild(string $name): void
    {
        $projector = $this->projector($name);

        $this->transactionManager->transactional(function () use ($projector, $name): void {
            // checkpointStore->reset() locks/zeroes the checkpoint row inside this transaction;
            // projector->reset() clears the read model. Replaying from 0 in the same transaction
            // makes the rebuild atomic.
            $this->checkpointStore->reset($name);
            $projector->reset();
            $this->project($projector, $name, 0);
        });
    }

    public function rebuildAll(): void
    {
        foreach ($this->projectors as $projector) {
            $this->rebuild($projector->name());
        }
    }

    private function project(Projector $projector, string $name, int $from): void
    {
        $cursor = $from;

        do {
            $applied = 0;

            foreach ($this->eventStore->stream($cursor, $projector->subscribedTo(), self::BATCH) as $storedEvent) {
                $projector->project($this->read($storedEvent));
                $cursor = $storedEvent->sequence;
                ++$applied;
            }

            if ($cursor > $from) {
                $this->checkpointStore->advance($name, $cursor);
            }
        } while (self::BATCH === $applied);
    }

    private function read(StoredEvent $storedEvent): DomainEvent
    {
        try {
            return $this->deserializer->deserialize($storedEvent);
        } catch (Throwable $throwable) {
            throw CorruptEventStoreRow::unreadable(
                $storedEvent->eventName,
                $storedEvent->eventVersion,
                $storedEvent->sequence,
                $throwable,
            );
        }
    }

    private function projector(string $name): Projector
    {
        foreach ($this->projectors as $projector) {
            if ($projector->name() === $name) {
                return $projector;
            }
        }

        throw new InvalidArgumentException(\sprintf('No projector is registered under "%s".', $name));
    }
}
