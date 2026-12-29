<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Infrastructure\Persistence\Doctrine;

use Erpify\Documents\Document\Domain\OwnedRow;

/** The rows a sweep's list read back, each with its organization. */
final class OwnedRows
{
    private function __construct()
    {
    }

    /**
     * @param list<array{organization_id: string, id: string}> $rows
     *
     * @return list<OwnedRow>
     */
    public static function of(array $rows): array
    {
        return \array_map(
            static fn (array $row): OwnedRow => new OwnedRow($row['organization_id'], $row['id']),
            $rows,
        );
    }
}
