<?php

declare(strict_types=1);

namespace Erpify\Backoffice\Audit\Application\Export;

/**
 * One RFC 4180 record whose cells a spreadsheet shows as text and never evaluates.
 *
 * A cell is a formula to a spreadsheet when it starts with `=`, `+`, `-` or `@`, in their look-alike forms too
 * (full-width, small, and the mathematical minus), with or without blanks before them. An apostrophe in front of that
 * character is what stops it. The same is done after every character a reader may split on, because a spreadsheet
 * whose list separator is `;` cuts a quoted `a;=1` in two and evaluates the second half.
 */
final readonly class SpreadsheetSafeRecord
{
    private const string FORMULA_START = '/(^|[;,|\t\r\n])([\s\p{Z}\p{C}"]*)'
        . '(?=[=+\-@＝＋－＠\x{2212}\x{FE62}\x{FE63}\x{FE66}])/u';

    /**
     * @param list<string> $cells
     */
    public static function of(array $cells, CsvSeparator $separator): string
    {
        return \implode($separator->character(), \array_map(self::cell(...), $cells)) . "\r\n";
    }

    private static function cell(string $cell): string
    {
        // Null when the bytes are not UTF-8, where nothing can be said of what a reader sees first: neutralised whole.
        $safe = \preg_replace(self::FORMULA_START, "$1$2'", $cell) ?? "'" . $cell;

        return false === \strpbrk($safe, "\",;|\t\r\n") ? $safe : '"' . \str_replace('"', '""', $safe) . '"';
    }
}
