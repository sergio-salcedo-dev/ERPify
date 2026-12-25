<?php

declare(strict_types=1);

namespace Erpify\Iam\Preferences\Domain\Enum;

/**
 * The language a person chose to be spoken to in. The backing values are the wire contract and the tokens the
 * client resolves a page's language from, so a case is renamed on both sides or on neither.
 */
enum Language: string
{
    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return \array_map(static fn (self $language): string => $language->value, self::cases());
    }
    case ENGLISH = 'en';
    case SPANISH = 'es';
}
