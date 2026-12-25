<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Persistence\Fixtures;

use Erpify\Shared\Search\Infrastructure\Persistence\Keyset\KeysetPaginator;
use Erpify\Tests\Support\ConstructorDependents;

/**
 * Who paginates by keyset under `api/src`, read off the constructors: the entry points are the classes
 * holding the {@see KeysetPaginator}, and the repositories are the classes holding an entry point. Derived,
 * so a front or a repository added later is in the universe from the commit that adds it.
 *
 * @internal
 */
final class KeysetHolders
{
    /**
     * @return list<class-string> sorted
     */
    public static function entryPoints(): array
    {
        return ConstructorDependents::of(KeysetPaginator::class);
    }

    /**
     * @return list<class-string> sorted, each once
     */
    public static function repositories(): array
    {
        $holders = [];

        foreach (self::entryPoints() as $entryPoint) {
            $holders = [...$holders, ...ConstructorDependents::of($entryPoint)];
        }

        $holders = \array_values(\array_unique($holders));
        \sort($holders);

        return $holders;
    }
}
