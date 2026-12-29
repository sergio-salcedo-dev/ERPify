<?php

declare(strict_types=1);

namespace Erpify\Shared\Event\Infrastructure\Messenger\Maintenance;

use Erpify\Shared\Event\Application\ProjectionRunner;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * It never waits for a projection somebody holds. The worker of the schedules runs one tick at a time, so behind a
 * transaction that stays open it would stop them all, the one that reports such a transaction among them.
 */
#[AsMessageHandler(handles: CatchUpProjectionsMessage::class)]
final readonly class CatchUpProjectionsHandler
{
    public function __construct(private ProjectionRunner $projectionRunner)
    {
    }

    public function __invoke(): void
    {
        $this->projectionRunner->catchUpWhatIsFree();
    }
}
