<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

use RuntimeException;
use Symfony\Component\Yaml\Yaml;

/**
 * Reader of the two tenancy registries at the api root, which share one line grammar:
 *
 *   <key> => <verdict> [:: <clause>]... [:: unscoped until mt-<n>]
 *
 * A malformed or duplicated line throws rather than being skipped: a line nobody parsed classifies nothing
 * while reading as if it did, and last-wins would let a second line quietly replace the first.
 *
 * @internal test support
 */
final class TenancyRegistry
{
    private const string OWED = '/^unscoped until (mt-\d+)$/';

    private const string STORIES = '/_bmad-output/specs/spec-multi-tenancy/stories.yaml';

    /**
     * @return array<string, TenancyDeclaration> by key
     */
    public static function read(string $path): array
    {
        $declarations = [];

        foreach (AllowlistFile::entries($path) as $line) {
            [$key, $declaration] = self::parse($line);

            if (isset($declarations[$key])) {
                throw new RuntimeException(\sprintf('Duplicate line for "%s".', $key));
            }

            $declarations[$key] = $declaration;
        }

        return $declarations;
    }

    /**
     * @return array{string, TenancyDeclaration}
     */
    public static function parse(string $line): array
    {
        $sides = \array_map(\trim(...), \explode(' => ', $line, 2));
        $fields = \array_map(\trim(...), \explode(' :: ', $sides[1] ?? ''));

        if ('' === $sides[0] || \in_array('', $fields, true)) {
            throw new RuntimeException('Malformed line (expected `<key> => <verdict> [:: <clause>]`): ' . $line);
        }

        $owedTo = null;

        if (1 === \preg_match(self::OWED, $fields[\count($fields) - 1], $owed)) {
            $owedTo = $owed[1];
            \array_pop($fields);
        }

        $verdict = \array_shift($fields);

        // The suffix anywhere but last, or misspelt, would otherwise pass as an ordinary clause.
        if (null === $verdict || \str_contains(\implode(' ', [$verdict, ...$fields]), 'unscoped')) {
            throw new RuntimeException('`unscoped until mt-<n>` is the last field, after a verdict: ' . $line);
        }

        return [$sides[0], new TenancyDeclaration($verdict, $fields, $owedTo)];
    }

    /**
     * The ids of the stories a line may be owed to.
     *
     * @return list<string>
     */
    public static function storyIds(): array
    {
        $file = RepositoryRoot::path() . self::STORIES;
        $stories = \is_file($file) ? Yaml::parseFile($file) : null;

        if (!\is_array($stories)) {
            throw new RuntimeException("The epic's stories cannot be read, so no owed line can be checked: " . $file);
        }

        return \array_values(\array_filter(\array_column($stories, 'id'), \is_string(...)));
    }

    /**
     * @param array<string, TenancyDeclaration> $declarations
     * @param list<string>                      $storyIds
     *
     * @return list<string> one line per declaration owed to a story that does not exist
     */
    public static function owedToNobody(array $declarations, array $storyIds): array
    {
        $violations = [];

        foreach ($declarations as $key => $declaration) {
            \preg_match_all('/\buntil (mt-\d+)/', \implode("\n", $declaration->clauses), $named);
            $owedTo = \array_filter([$declaration->owedTo, ...$named[1]], \is_string(...));

            foreach (\array_diff($owedTo, $storyIds) as $story) {
                $violations[] = \sprintf('%s: owed to %s, which is not a story.', $key, $story);
            }
        }

        return $violations;
    }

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
                static fn (string $key): string => $key . ': unclassified.',
                \array_values(\array_diff($universe, \array_keys($declarations))),
            ),
            ...\array_map(
                static fn (string $key): string => $key . ': classified, but it does not exist.',
                \array_values(\array_diff(\array_keys($declarations), $universe)),
            ),
        ];
    }
}
