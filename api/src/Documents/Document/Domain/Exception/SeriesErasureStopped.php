<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Domain\Exception;

use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;
use Erpify\Shared\ErrorContract\Domain\Exception\ServiceUnavailable;
use Throwable;

/**
 * A series erasure stopped before it reached every version: a version's ledger write or transaction failed, or the
 * series row was held past its lock wait. Whatever stopped it, the caller's next step is the same one, which is why the
 * causes share a type and a type of their own: a single erasure's "nothing was erased" is false once a version is gone,
 * and its "may still complete" is false of the versions never started. The cause travels as the previous exception.
 */
final class SeriesErasureStopped extends DomainException implements ServiceUnavailable
{
    public const string TYPE = 'document-series-erasure-stopped';

    public static function because(Throwable $cause): self
    {
        return new self(
            type: self::TYPE,
            title: 'The series erasure stopped before it finished, and versions may remain. '
                . 'Repeat the request until none remains.',
            previous: $cause,
        );
    }
}
