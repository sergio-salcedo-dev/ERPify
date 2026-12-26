<?php

declare(strict_types=1);

namespace Erpify\Backoffice\Audit\Domain\Exception;

use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;
use Erpify\Shared\ErrorContract\Domain\Exception\ServiceUnavailable;

/**
 * The matching rows could not be read in the time an export may take to prepare, so nothing was sent. Fewer rows, or
 * a less busy database, may fit.
 */
final class AuditExportTooSlow extends DomainException implements ServiceUnavailable
{
    public const string TYPE = 'audit-export-too-slow';

    public static function create(): self
    {
        return new self(
            type: self::TYPE,
            title: 'The export took too long to prepare. Narrow the dates or try again later.',
        );
    }
}
