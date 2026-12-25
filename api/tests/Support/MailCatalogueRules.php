<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

use IntlException;
use MessageFormatter;

/**
 * What the mail catalogue must hold: every phrase the code names and no other, in each language, with the arguments
 * the code hands over, and as plain words.
 *
 * @internal test support
 */
final class MailCatalogueRules
{
    /**
     * @param array<string, list<string>>            $named      argument names by key, as the code spells them
     * @param array<string, array<array-key, mixed>> $catalogues flat entries by key, by locale
     *
     * @return list<string>
     */
    public static function violations(array $named, array $catalogues): array
    {
        $violations = [];

        foreach ($catalogues as $locale => $entries) {
            foreach (\array_diff(\array_keys($named), \array_keys($entries)) as $missing) {
                $violations[] = \sprintf('%s: "%s" is named by the code and has no entry.', $locale, $missing);
            }

            foreach ($entries as $key => $message) {
                foreach (self::faultsOf((string) $key, $message, $named, $entries, $locale) as $fault) {
                    $violations[] = \sprintf('%s: "%s" %s.', $locale, $key, $fault);
                }
            }
        }

        return [...$violations, ...self::untranslated($catalogues)];
    }

    /**
     * The placeholders of an ICU message, each with its type. A one-word branch of a plural reads as one too, which
     * reds rather than passes.
     *
     * @return list<string> sorted
     */
    public static function argumentsOf(string $message): array
    {
        \preg_match_all('/\{\s*(\w+)\s*(?:,\s*(\w+)\s*,|\})/', $message, $matches, PREG_SET_ORDER);
        $arguments = \array_unique(\array_map(
            static fn (array $match): string => \rtrim($match[1] . ':' . ($match[2] ?? ''), ':'),
            $matches,
        ));
        \sort($arguments);

        return $arguments;
    }

    /**
     * @param array<string, list<string>> $named
     * @param array<array-key, mixed>     $entries
     *
     * @return list<string>
     */
    private static function faultsOf(string $key, mixed $message, array $named, array $entries, string $locale): array
    {
        if (!isset($named[$key])) {
            return ['is named by nothing: remove the entry'];
        }

        if (!\is_string($message) || '' === \trim($message) || $message === $key) {
            return ['has no words'];
        }

        if (!self::isReadable($message, $locale)) {
            return ['is not a message ICU can read'];
        }

        return [...self::argumentFaults($key, $message, $named[$key]), ...self::copyFaults($key, $message, $entries)];
    }

    /**
     * @param list<string> $given
     *
     * @return list<string>
     */
    private static function argumentFaults(string $key, string $message, array $given): array
    {
        $arguments = \array_map(
            static fn (string $argument): string => \explode(':', $argument)[0],
            self::argumentsOf($message),
        );

        $faults = $arguments === $given ? [] : [\sprintf(
            'takes [%s] and is given [%s]',
            \implode(', ', $arguments),
            \implode(', ', $given),
        )];

        if ([] !== $arguments && 1 === \preg_match('/(?:^|\.)subject\w*$/', $key)) {
            $faults[] = 'is a subject and takes an argument';
        }

        return $faults;
    }

    /**
     * @param array<array-key, mixed> $entries
     *
     * @return list<string>
     */
    private static function copyFaults(string $key, string $message, array $entries): array
    {
        $faults = 1 === \preg_match('/[<>]|&\w+;/', $message) ? ['holds markup: the template owns it'] : [];

        if (!self::emphasisIsAPartOfItsGuidance($key, $message, $entries)) {
            $faults[] = 'is not one part of the guidance beside it';
        }

        return $faults;
    }

    private static function isReadable(string $message, string $locale): bool
    {
        try {
            new MessageFormatter($locale, $message);
        } catch (IntlException) {
            return false;
        }

        return true;
    }

    /**
     * @param array<array-key, mixed> $entries
     */
    private static function emphasisIsAPartOfItsGuidance(string $key, string $message, array $entries): bool
    {
        if (!\str_ends_with($key, '.emphasis')) {
            return true;
        }

        $guidance = $entries[\substr($key, 0, -\strlen('emphasis')) . 'guidance'] ?? null;

        return \is_string($guidance) && 1 === \substr_count($guidance, $message);
    }

    /**
     * Two languages with the same words, or with one placeholder read as a different type.
     *
     * @param array<string, array<array-key, mixed>> $catalogues
     *
     * @return list<string>
     */
    private static function untranslated(array $catalogues): array
    {
        $violations = [];
        $source = \array_first($catalogues) ?? [];

        foreach (\array_slice($catalogues, 1) as $locale => $entries) {
            foreach (\array_intersect_key($entries, $source) as $key => $message) {
                $original = $source[$key] ?? null;

                if (!\is_string($message) || !\is_string($original)) {
                    continue;
                }

                if ($message === $original && \str_contains($message, ' ')) {
                    $violations[] = \sprintf('%s: "%s" is not translated.', $locale, $key);
                }

                if (self::argumentsOf($message) !== self::argumentsOf($original)) {
                    $violations[] = \sprintf('%s: "%s" does not take the arguments of the original.', $locale, $key);
                }
            }
        }

        return $violations;
    }
}
