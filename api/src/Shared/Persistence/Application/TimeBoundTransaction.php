<?php

declare(strict_types=1);

namespace Erpify\Shared\Persistence\Application;

use Throwable;

/**
 * A {@see TransactionManager} for work that gives up instead of keeping others waiting for the rows it holds.
 */
interface TimeBoundTransaction
{
    /**
     * Not inside another transaction: the time would run out for that one as well.
     *
     * @template T
     *
     * @param callable(): T $work
     *
     * @throws TimeRanOut when a lock, a statement or the whole took longer than its bound; nothing was changed
     * @throws Throwable  whatever else the work raised, as it was; nothing was changed
     *
     * @return T
     */
    public function run(TimeBound $bound, callable $work): mixed;
}
