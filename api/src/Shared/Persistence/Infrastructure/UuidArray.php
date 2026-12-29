<?php

declare(strict_types=1);

namespace Erpify\Shared\Persistence\Infrastructure;

/**
 * Ids as the literal of one PostgreSQL array parameter, for `id = ANY(CAST(:ids AS uuid[]))`. A list bound as
 * `IN (:ids)` is one parameter per id, and the protocol carries 65535 of them; a statement whose text changes with the
 * number of ids is also planned anew for each.
 */
final readonly class UuidArray
{
    /**
     * An element that is not an id is refused by the cast, never read as syntax of the array: a UUID has no character
     * the literal gives a meaning to, and the server compares whatever arrives as one.
     *
     * @param list<string> $ids
     */
    public static function literal(array $ids): string
    {
        return '{' . \implode(',', $ids) . '}';
    }
}
