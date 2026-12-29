<?php

declare(strict_types=1);

namespace Erpify\Shared\Event\Infrastructure\Messenger\Maintenance;

/**
 * Scheduler tick that looks for a transaction that appended to the log and has stayed open. Every projection waits for
 * it, and nothing else shows it: the writes go on and the counts merely stop moving.
 */
final readonly class ReportEventLogHoldMessage
{
    public function __construct(
        public int $maxSeconds = 300,
    ) {
    }
}
