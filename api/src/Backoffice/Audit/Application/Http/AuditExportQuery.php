<?php

declare(strict_types=1);

namespace Erpify\Backoffice\Audit\Application\Http;

use Erpify\Backoffice\Audit\Application\Export\CsvSeparator;

/**
 * What the export's query string says beyond the timeline's own search: how the file is written, never what is in it.
 */
final readonly class AuditExportQuery
{
    public function __construct(public CsvSeparator $separator = CsvSeparator::Comma)
    {
    }
}
