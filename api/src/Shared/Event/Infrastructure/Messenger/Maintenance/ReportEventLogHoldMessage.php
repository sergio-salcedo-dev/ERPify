<?php

declare(strict_types=1);

namespace Erpify\Shared\Event\Infrastructure\Messenger\Maintenance;

/**
 * Scheduler tick that looks for a transaction that appended to the log and has stayed open. Projections stop
 * short of its event. If it also projected, inside itself, it keeps their checkpoints, and every use case that projects
 * in its own transaction waits for it, a sign-in among them.
 */
final readonly class ReportEventLogHoldMessage
{
    public function __construct(
        public int $maxSeconds = 300,
    ) {
    }
}
