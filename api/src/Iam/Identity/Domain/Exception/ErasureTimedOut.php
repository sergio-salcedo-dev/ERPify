<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Domain\Exception;

use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;
use Erpify\Shared\ErrorContract\Domain\Exception\ServiceUnavailable;
use Throwable;

/**
 * Raised when an erasure was given up because a lock or a statement took longer than it may. Everything was undone, so
 * whoever asked may ask again; when it repeats, the operator's command does the same act without the limit.
 */
final class ErasureTimedOut extends DomainException implements ServiceUnavailable
{
    public function __construct(Throwable $previous)
    {
        parent::__construct(
            type: 'erasure-timed-out',
            title: 'The erasure took too long and was undone. Try again; if it repeats, ask the operator to do it.',
            previous: $previous,
        );
    }
}
