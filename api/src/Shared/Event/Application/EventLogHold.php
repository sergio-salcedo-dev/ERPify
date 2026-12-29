<?php

declare(strict_types=1);

namespace Erpify\Shared\Event\Application;

/**
 * An open transaction that appended to the log: no projection goes past the place it holds until it ends.
 */
final readonly class EventLogHold
{
    public function __construct(
        public int $databaseProcess,
        public int $openForSeconds,
    ) {
    }
}
