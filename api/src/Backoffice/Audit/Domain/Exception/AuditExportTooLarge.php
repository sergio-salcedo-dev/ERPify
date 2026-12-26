<?php

declare(strict_types=1);

namespace Erpify\Backoffice\Audit\Domain\Exception;

use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;
use Erpify\Shared\ErrorContract\Domain\Exception\InvalidSearchCriteria;

/**
 * The criteria match more rows than one export may hold. A refusal rather than a shortened file: a truncated trail
 * reads like a complete one. Only the limit travels — never how many rows matched, which was not counted.
 */
final class AuditExportTooLarge extends DomainException implements InvalidSearchCriteria
{
    public const string TYPE = 'audit-export-too-large';

    public static function moreThan(int $maxRows): self
    {
        return new self(
            type: self::TYPE,
            title: 'Too many entries to export. Narrow the dates and try again.',
            context: ['maxRows' => $maxRows],
        );
    }
}
