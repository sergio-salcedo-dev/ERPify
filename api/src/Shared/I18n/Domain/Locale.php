<?php

declare(strict_types=1);

namespace Erpify\Shared\I18n\Domain;

/**
 * The languages the API speaks. The set is closed: a value arriving in a header, a body or a stored row is a
 * candidate until {@see self::tryFrom()} admits it, and only an admitted one reaches a catalogue or a response.
 *
 * The backing values are the wire contract of a person's stored language and the tokens a client resolves a page's
 * language from, so a case is renamed on both sides or on neither. The column that stores one lists them in a check.
 */
enum Locale: string
{
    /**
     * The language every message is written in at its source. It needs no catalogue, and it is the answer to a
     * request that asks for no supported language: a client that sends no preference is a machine until it says
     * otherwise, so the installation's own language does not decide for it.
     */
    public static function source(): self
    {
        return self::EN;
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return \array_map(static fn (self $locale): string => $locale->value, self::cases());
    }
    case EN = 'en';
    case ES = 'es';
}
