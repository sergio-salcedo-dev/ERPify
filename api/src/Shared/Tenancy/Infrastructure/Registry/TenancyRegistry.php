<?php

declare(strict_types=1);

namespace Erpify\Shared\Tenancy\Infrastructure\Registry;

/**
 * The only reader of the three tenancy registries at the api root, which share one line grammar:
 *
 *   <key> => <verdict> [:: <clause>]... [:: unscoped until mt-<n>]
 *
 * It answers with every line or throws. A malformed or repeated line is not skipped: a line nobody parsed classifies
 * nothing while reading as if it did, and last-wins would let a second line quietly replace the first. Neither is a
 * file that was cut short: each one ends with {@see END}.
 */
final class TenancyRegistry
{
    /** The last line of each file. A copy that stops earlier parses, and lacks lines nobody would miss. */
    public const string END = '# end';

    private const string OWED = '/^unscoped until (mt-\d+)$/';

    /**
     * @return non-empty-array<string, TenancyDeclaration> by key
     */
    public static function read(string $path): array
    {
        $declarations = [];

        foreach (self::lines($path) as $line) {
            if ('' === $line || \str_starts_with($line, '#')) {
                continue;
            }

            [$key, $declaration] = self::parse($line);

            if (isset($declarations[$key])) {
                throw new UnusableTenancyRegistry(\sprintf('Duplicate line for "%s".', $key));
            }

            $declarations[$key] = $declaration;
        }

        return [] === $declarations
            ? throw new UnusableTenancyRegistry('The registry classifies nothing.')
            : $declarations;
    }

    /**
     * @return non-empty-list<string>
     */
    private static function lines(string $path): array
    {
        $raw = \is_file($path) && \is_readable($path) ? \file_get_contents($path) : false;

        if (false === $raw) {
            throw new UnusableTenancyRegistry('The registry cannot be read.');
        }

        $lines = \array_map(\trim(...), \explode("\n", \rtrim($raw)));

        if (self::END !== $lines[\count($lines) - 1]) {
            throw new UnusableTenancyRegistry(\sprintf('The registry does not end with `%s`.', self::END));
        }

        return $lines;
    }

    /**
     * @return array{string, TenancyDeclaration}
     */
    public static function parse(string $line): array
    {
        $sides = \array_map(\trim(...), \explode(' => ', $line, 2));
        $fields = \array_map(\trim(...), \explode(' :: ', $sides[1] ?? ''));

        if ('' === $sides[0] || \in_array('', $fields, true)) {
            throw new UnusableTenancyRegistry(
                'Malformed line (expected `<key> => <verdict> [:: <clause>]`): ' . $line,
            );
        }

        $owedTo = null;

        if (1 === \preg_match(self::OWED, $fields[\count($fields) - 1], $owed)) {
            $owedTo = $owed[1];
            \array_pop($fields);
        }

        $verdict = \array_shift($fields);

        // The suffix anywhere but last, or misspelt, would otherwise pass as an ordinary clause.
        if (null === $verdict || \str_contains(\implode(' ', [$verdict, ...$fields]), 'unscoped')) {
            throw new UnusableTenancyRegistry('`unscoped until mt-<n>` is the last field, after a verdict: ' . $line);
        }

        return [$sides[0], new TenancyDeclaration($verdict, $fields, $owedTo)];
    }
}
