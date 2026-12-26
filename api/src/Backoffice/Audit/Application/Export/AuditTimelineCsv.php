<?php

declare(strict_types=1);

namespace Erpify\Backoffice\Audit\Application\Export;

use Erpify\Backoffice\Audit\Application\Resource\AuditTimelineResource;
use Erpify\Backoffice\Audit\Domain\AuditTimelineEntry;

/**
 * The audit timeline as CSV text: UTF-8 with a byte order mark (without it a spreadsheet reads the file in the
 * machine's own encoding), a header of the machine names the timeline route answers with, and one record per entry.
 * An absent value is an empty cell and a flag is `true` or `false`. The header and the values are the same whatever
 * the reader's language, so a file can be compared with another one or read by a program.
 */
final readonly class AuditTimelineCsv
{
    /** The fields of {@see AuditTimelineResource}, in its order: the file shows what the timeline shows. */
    public const array COLUMNS = [
        'id',
        'occurredOn',
        'level',
        'action',
        'actorType',
        'actorId',
        'correlationId',
        'resourceType',
        'resourceId',
        'actorErased',
        'resourceErased',
    ];

    private const string BYTE_ORDER_MARK = "\u{FEFF}";

    public function header(): string
    {
        return self::BYTE_ORDER_MARK . SpreadsheetSafeRecord::of(self::COLUMNS);
    }

    public function row(AuditTimelineEntry $entry): string
    {
        return SpreadsheetSafeRecord::of([
            $entry->id,
            $entry->occurredOn->format(AuditTimelineResource::OCCURRED_ON_FORMAT),
            $entry->level,
            $entry->action,
            $entry->actorType,
            $entry->actorId ?? '',
            $entry->correlationId ?? '',
            $entry->resourceType ?? '',
            $entry->resourceId ?? '',
            $entry->actorErased ? 'true' : 'false',
            $entry->resourceErased ? 'true' : 'false',
        ]);
    }
}
