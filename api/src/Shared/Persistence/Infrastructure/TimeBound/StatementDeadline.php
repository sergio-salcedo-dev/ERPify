<?php

declare(strict_types=1);

namespace Erpify\Shared\Persistence\Infrastructure\TimeBound;

use Erpify\Shared\Persistence\Application\TimeBound;
use Erpify\Shared\Persistence\Application\TimeRanOut;
use LogicException;

/**
 * The bound the work in flight runs under, and what of it is left for the statement about to run.
 */
final class StatementDeadline
{
    private const int NANOSECONDS_IN_A_MILLISECOND = 1_000_000;

    private ?TimeBound $bound = null;

    private float $startedAt = 0.0;

    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function during(TimeBound $bound, callable $work): mixed
    {
        if ($this->bound instanceof TimeBound) {
            throw new LogicException('A bounded transaction was started inside another one.');
        }

        $this->bound = $bound;
        $this->startedAt = (float) \hrtime(true);

        try {
            return $work();
        } finally {
            $this->bound = null;
        }
    }

    /**
     * @throws TimeRanOut when nothing is left
     *
     * @return array<string, int> the PostgreSQL setting of each bound, in milliseconds; empty when there is none
     */
    public function settings(): array
    {
        if (!$this->bound instanceof TimeBound) {
            return [];
        }

        $settings = ['lock_timeout' => $this->bound->lockMilliseconds];
        $left = $this->left($this->bound->wholeMilliseconds);
        $statement = \min($this->bound->statementMilliseconds ?? PHP_INT_MAX, $left ?? PHP_INT_MAX);

        return PHP_INT_MAX === $statement ? $settings : [...$settings, 'statement_timeout' => $statement];
    }

    /**
     * @throws TimeRanOut when nothing is left
     */
    public function ensureSomeIsLeft(): void
    {
        $this->left($this->bound?->wholeMilliseconds);
    }

    private function left(?int $wholeMilliseconds): ?int
    {
        if (null === $wholeMilliseconds) {
            return null;
        }

        $left = $wholeMilliseconds
            - (int) (((float) \hrtime(true) - $this->startedAt) / self::NANOSECONDS_IN_A_MILLISECOND);

        return $left > 0 ? $left : throw new TimeRanOut();
    }
}
