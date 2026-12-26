<?php

declare(strict_types=1);

namespace Erpify\Backoffice\Audit\Application\Export;

/**
 * What stands between two cells. A spreadsheet that opens a file directly splits it on its own locale's list
 * separator, which is the semicolon wherever the comma is the decimal mark.
 */
enum CsvSeparator: string
{
    public function character(): string
    {
        return match ($this) {
            self::Comma => ',',
            self::Semicolon => ';',
        };
    }
    case Comma = 'comma';
    case Semicolon = 'semicolon';
}
