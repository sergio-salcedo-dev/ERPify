<?php

declare(strict_types=1);

namespace Erpify\Organization\Organization\Domain;

use LogicException;
use Spoofchecker;
use Transliterator;

/**
 * Whether two organization names are too close for a person of both to tell them apart: they read the same once case,
 * accents, spaces and what cannot be seen are put aside, or they are drawn the same with letters of other scripts.
 *
 * No script is turned into another on the way, because two names that only sound the same are two names. The two are
 * compared as they are written and in both cases, since which letters look alike depends on it.
 */
final class OrganizationNameLikeness
{
    /** Marks over a letter go with it apart from those of the scripts that write vowels that way. */
    private const string FOLD = 'NFKD; [\u0300-\u036F] Remove; Latin-ASCII; NFC';

    public static function areTooClose(string $one, string $other): bool
    {
        $drawings = new Spoofchecker();
        $one = self::visible($one);
        $other = self::visible($other);

        return \array_any(
            [
                [$one, $other],
                [\mb_strtolower($one), \mb_strtolower($other)],
                [\mb_strtoupper($one), \mb_strtoupper($other)],
            ],
            static fn (array $pair): bool => $pair[0] === $pair[1] || $drawings->areConfusable($pair[0], $pair[1]),
        );
    }

    private static function visible(string $name): string
    {
        // Spaces go first, because a line break is a control character too.
        $visible = \preg_replace(['/[\s\p{Z}\x{2800}]+/u', '/[\p{Cc}\p{Cf}\p{DI}]+/u'], [' ', ''], $name);
        $folded = Transliterator::create(self::FOLD)?->transliterate((string) $visible);

        if (!\is_string($folded)) {
            throw new LogicException('ICU could not fold a name; ext-intl or its rules are missing.');
        }

        return \trim((string) \preg_replace('/ +/', ' ', $folded));
    }
}
