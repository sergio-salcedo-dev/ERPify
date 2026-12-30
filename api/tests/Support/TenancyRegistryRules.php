<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

use Erpify\Shared\Tenancy\Infrastructure\Registry\TenancyDeclaration;
use RuntimeException;
use Symfony\Component\Yaml\Yaml;

/**
 * What every tenancy registry owes, whatever it classifies: a story behind each line that owes something, those words
 * for nothing else, and one line per member of what it covers.
 *
 * @internal test support
 */
final class TenancyRegistryRules
{
    /** The two marks a clause may carry. */
    private const string MARK = '/^no policy until mt-\d+(?=: )| until mt-\d+$/';

    private const string STORIES = '/_bmad-output/specs/spec-multi-tenancy/stories.yaml';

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
     * @return list<string> one line per declaration owed to a story that does not exist, or that uses
     *                      the words of a debt for something else
     */
    public static function owedToNobody(array $declarations, array $storyIds): array
    {
        $violations = [];

        foreach ($declarations as $key => $declaration) {
            $settled = \preg_replace(self::MARK, '', $declaration->clauses);

            if ((new TenancyDeclaration($declaration->verdict, $settled, null))->owesSomething()) {
                $violations[] = $key . ': `unscoped`, `until` and `no policy` say what is owed and nothing else, and '
                    . '`until` names its story.';
            }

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
