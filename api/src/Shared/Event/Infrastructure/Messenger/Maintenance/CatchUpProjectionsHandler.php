<?php

declare(strict_types=1);

namespace Erpify\Shared\Event\Infrastructure\Messenger\Maintenance;

use Erpify\Shared\Event\Application\ProjectionRunner;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Harmless beside a delivery or another tick: the row of the checkpoint puts them in turn and each goes on from it.
 */
#[AsMessageHandler(handles: CatchUpProjectionsMessage::class)]
final readonly class CatchUpProjectionsHandler
{
    public function __construct(private ProjectionRunner $projectionRunner)
    {
    }

    public function __invoke(): void
    {
        $this->projectionRunner->catchUpAll();
    }
}
