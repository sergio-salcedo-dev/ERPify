<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

use Erpify\Shared\ErrorContract\Application\ProblemLocaliser;
use Erpify\Shared\I18n\Domain\Locale;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\Translation\Loader\XliffFileLoader;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Yaml\Yaml;

/**
 * The translations of the constraint sentences and what they must hold.
 *
 * Two files answer for one language: the validator's own, and the application's, which is read after it and wins.
 *
 * @internal test support
 */
final class ConstraintTranslations
{
    public static function pathOf(Locale $locale): string
    {
        return \sprintf(
            '%s/translations/%s.%s.yaml',
            \dirname(ApiSourceFiles::root()),
            ProblemLocaliser::VIOLATIONS_DOMAIN,
            $locale->value,
        );
    }

    /**
     * @return array<array-key, mixed> what the application adds or rewords, by the English sentence
     */
    public static function ofTheApplication(Locale $locale): array
    {
        $entries = Yaml::parseFile(self::pathOf($locale));

        return \is_array($entries) ? $entries : throw new RuntimeException('The catalogue holds no entry.');
    }

    /**
     * @return array<array-key, mixed> what the validator ships
     */
    public static function ofTheValidator(Locale $locale): array
    {
        $path = \sprintf(
            '%s/Resources/translations/validators.%s.xlf',
            \dirname((string) (new ReflectionClass(Constraint::class))->getFileName()),
            $locale->value,
        );

        return (new XliffFileLoader())
            ->load($path, $locale->value, ProblemLocaliser::VIOLATIONS_DOMAIN)
            ->all(ProblemLocaliser::VIOLATIONS_DOMAIN)
        ;
    }

    /**
     * @param list<string>            $messages every sentence the application can refuse with
     * @param array<array-key, mixed> $own      {@see ofTheApplication()}
     * @param array<array-key, mixed> $shipped  {@see ofTheValidator()}
     *
     * @return list<string>
     */
    public static function violations(array $messages, array $own, array $shipped): array
    {
        $violations = [];

        foreach (\array_diff(\array_map(strval(...), \array_keys($own)), $messages) as $orphan) {
            $violations[] = \sprintf('"%s" has a translation and nothing says it: remove the entry.', $orphan);
        }

        foreach ($messages as $message) {
            $translation = $own[$message] ?? $shipped[$message] ?? null;

            $violations[] = match (true) {
                null === $translation => \sprintf('"%s" has no translation: add it to the catalogue.', $message),
                !\is_string($translation) || '' === \trim($translation) || $translation === $message => \sprintf(
                    '"%s" is not translated by its entry.',
                    $message,
                ),
                self::placeholdersIn($translation) !== self::placeholdersIn($message) => \sprintf(
                    '"%s" and its translation do not name the same placeholders.',
                    $message,
                ),
                \substr_count($translation, '|') !== \substr_count($message, '|') => \sprintf(
                    '"%s" and its translation do not have the same singular and plural forms.',
                    $message,
                ),
                default => null,
            };
        }

        return \array_values(\array_filter($violations, is_string(...)));
    }

    /**
     * @return list<string> sorted, each once
     */
    public static function placeholdersIn(string $message): array
    {
        \preg_match_all('/\{\{\s*[A-Za-z_]\w*\s*\}\}/', $message, $matches);
        $placeholders = \array_values(\array_unique($matches[0]));
        \sort($placeholders);

        return $placeholders;
    }
}
