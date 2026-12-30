<?php

declare(strict_types=1);

namespace Erpify\Shared\Persistence\Application;

use RuntimeException;
use Throwable;

/**
 * Work inside a {@see TimeBoundTransaction} went past its bound. All of it was undone. What it means to whoever asked
 * is the use case's to say.
 */
final class TimeRanOut extends RuntimeException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct('The transaction went past the time it was given.', previous: $previous);
    }
}
