<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Gate\TenantIsolation;

use Generator;

/**
 * What one organization's request did to the rows of another.
 *
 * @internal
 */
final class RowDifference
{
    /**
     * @param list<string> $before
     * @param list<string> $after
     * @param string       $shared a value both organizations hold by now, so a row carrying it may be the caller's
     *
     * @return Generator<int, string> one line per row that changed
     */
    public static function between(array $before, array $after, string $shared = ''): Generator
    {
        foreach (\array_diff($before, $after) as $row) {
            yield 'it changed or removed: ' . \substr($row, 0, 300);
        }

        foreach (\array_diff($after, $before) as $row) {
            if ('' === $shared || false === \stripos($row, $shared)) {
                yield 'it wrote about them: ' . \substr($row, 0, 300);
            }
        }
    }
}
