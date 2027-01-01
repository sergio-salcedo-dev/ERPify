<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

use Erpify\Shared\Tenancy\Infrastructure\Registry\TenancyDeclaration;

/**
 * What every tenancy registry owes, whatever it classifies: one line per member of what it covers.
 *
 * @internal test support
 */
final class TenancyRegistryRules
{
    public const string UNCLASSIFIED = 'unclassified. It is isolated and given its line in the change that adds it: '
        . 'docs/rules/database.md, "Scoping a context by organization".';

    /**
     * @param array<string, TenancyDeclaration> $declarations
     * @param list<string>                      $universe
     *
     * @return list<string> one line per member with no declaration and per declaration with no member
     */
    public static function mismatches(array $declarations, array $universe): array
    {
        return [
            ...\array_map(
                static fn (string $key): string => $key . ': ' . self::UNCLASSIFIED,
                \array_values(\array_diff($universe, \array_keys($declarations))),
            ),
            ...\array_map(
                static fn (string $key): string => $key . ': classified, but it does not exist.',
                \array_values(\array_diff(\array_keys($declarations), $universe)),
            ),
        ];
    }
}
