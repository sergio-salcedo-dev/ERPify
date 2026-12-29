<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\Exception\RemovalTimedOut;

/**
 * A transaction that gives up instead of keeping others waiting. A removal holds the lock every act on the people of
 * the organization takes, for as long as rewriting the person's rows lasts.
 */
interface TimeBoundTransaction
{
    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @throws RemovalTimedOut when a lock or a statement took longer than the bound; nothing was changed
     *
     * @return T
     */
    public function run(callable $work): mixed;
}
