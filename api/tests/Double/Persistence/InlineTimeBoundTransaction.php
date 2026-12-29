<?php

declare(strict_types=1);

namespace Erpify\Tests\Double\Persistence;

use Erpify\Shared\Persistence\Application\TimeBound;
use Erpify\Shared\Persistence\Application\TimeBoundTransaction;
use Override;

/**
 * Runs the work at once and with no transaction, keeping the bounds it was asked for.
 */
final class InlineTimeBoundTransaction implements TimeBoundTransaction
{
    /** @var list<TimeBound> */
    public array $bounds = [];

    #[Override]
    public function run(TimeBound $bound, callable $work): mixed
    {
        $this->bounds[] = $bound;

        return $work();
    }
}
