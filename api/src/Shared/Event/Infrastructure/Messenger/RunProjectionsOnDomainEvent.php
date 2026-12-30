<?php

declare(strict_types=1);

namespace Erpify\Shared\Event\Infrastructure\Messenger;

use Erpify\Shared\Event\Application\ProjectionRunner;
use Erpify\Shared\Event\Domain\DomainEvent;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Live trigger for projection catch-up: after any domain event is delivered, the projectors that consume it run forward
 * from their checkpoints. Correctness (ordering, exactly-once) comes from the checkpoint in {@see ProjectionRunner},
 * not from this firing: it reads the permanent `event_store` and takes no more than the name from the delivered
 * message, so a duplicated delivery changes nothing and a missed one is made up for by the next, or by the tick of
 * every minute.
 *
 * An event no transport routes is handled here inside the transaction of whoever published it, a sign-in among them, so
 * a projection it does not feed must not be touched. Decision D11 in docs/adr/event-store-and-projections.md.
 */
#[AsMessageHandler]
final readonly class RunProjectionsOnDomainEvent
{
    public function __construct(private ProjectionRunner $projectionRunner)
    {
    }

    public function __invoke(DomainEvent $event): void
    {
        $this->projectionRunner->catchUpSubscribersOf($event::eventName());
    }
}
