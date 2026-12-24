<?php

declare(strict_types=1);

namespace Erpify\Iam\Preferences\Domain\Enum;

/**
 * The appearance a person chose for the application. The backing values are the wire contract and the
 * strings the client's theming library applies, so a case is renamed on both sides or on neither.
 */
enum Theme: string
{
    case LIGHT = 'light';
    case DARK = 'dark';
    case SYSTEM = 'system';

    /**
     * What a person who never chose gets: the device decides.
     */
    public static function default(): self
    {
        return self::SYSTEM;
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return \array_map(static fn (self $theme): string => $theme->value, self::cases());
    }
}
