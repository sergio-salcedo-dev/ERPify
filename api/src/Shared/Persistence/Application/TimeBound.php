<?php

declare(strict_types=1);

namespace Erpify\Shared\Persistence\Application;

use InvalidArgumentException;

/**
 * How long a transaction may wait and work, in milliseconds. Whatever is `null` has no bound.
 */
final readonly class TimeBound
{
    /**
     * @param int      $lockMilliseconds      the longest wait for one lock
     * @param int|null $statementMilliseconds the longest one statement may run, its waits included
     * @param int|null $wholeMilliseconds     the longest from the start to the last statement
     */
    public function __construct(
        public int $lockMilliseconds,
        public ?int $statementMilliseconds = null,
        public ?int $wholeMilliseconds = null,
    ) {
        // Zero is no bound at all for PostgreSQL, so it is not a way to ask for a short one.
        if (\min($lockMilliseconds, $statementMilliseconds ?? 1, $wholeMilliseconds ?? 1) < 1) {
            throw new InvalidArgumentException('A time bound is at least one millisecond.');
        }
    }
}
