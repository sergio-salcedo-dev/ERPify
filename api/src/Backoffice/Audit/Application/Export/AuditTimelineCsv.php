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
    /**
     * The fields of {@see AuditTimelineResource} in its order, without `id`: the entry's id survives an erasure, so a
     * file taken before one would lead from the pseudonym in the trail back to the person, row by row.
     */
    public const array COLUMNS = [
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

    public function header(CsvSeparator $separator): string
    {
        return self::BYTE_ORDER_MARK . SpreadsheetSafeRecord::of(self::COLUMNS, $separator);
    }

    /**
     * The identifier of an erased actor or resource is left empty, as the timeline on screen leaves it: what is stored
     * there is the pseudonym that stands in for a person.
     */
    public function row(AuditTimelineEntry $entry, CsvSeparator $separator): string
    {
        return SpreadsheetSafeRecord::of([
            $entry->occurredOn->format(AuditTimelineResource::OCCURRED_ON_FORMAT),
            $entry->level,
            $entry->action,
            $entry->actorType,
            $entry->actorErased ? '' : ($entry->actorId ?? ''),
            $entry->correlationId ?? '',
            $entry->resourceType ?? '',
            $entry->resourceErased ? '' : ($entry->resourceId ?? ''),
            $entry->actorErased ? 'true' : 'false',
            $entry->resourceErased ? 'true' : 'false',
        ], $separator);
    }
}
