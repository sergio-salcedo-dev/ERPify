<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

/**
 * What a catalogue of problem titles must hold: exactly one sentence per `type`, and no argument.
 *
 * An argument is refused because a title is looked up with none: the pattern would fail to format, and passing it
 * a value would put something from the request inside an ICU message.
 *
 * @internal test support
 */
final class TranslationCoverageRules
{
    /**
     * @param list<string>            $types   every type the application mints
     * @param array<array-key, mixed> $entries the catalogue, by type
     *
     * @return list<string>
     */
    public static function violations(array $types, array $entries): array
    {
        $violations = [];

        foreach (\array_diff($types, \array_keys($entries)) as $missing) {
            $violations[] = \sprintf('"%s" is minted and has no title: add it to the catalogue.', $missing);
        }

        foreach ($entries as $type => $title) {
            if (!\in_array($type, $types, true)) {
                $violations[] = \sprintf('"%s" has a title and nothing mints it: remove the entry.', $type);
            } elseif (!\is_string($title) || '' === \trim($title) || $title === $type) {
                $violations[] = \sprintf('"%s" has no sentence for a title.', $type);
            } elseif (false !== \strpbrk($title, '{}')) {
                $violations[] = \sprintf('"%s" takes an argument: a title is one fixed sentence.', $type);
            }
        }

        return $violations;
    }
}
