<?php

declare(strict_types=1);

namespace Erpify\Shared\I18n\Application;

use Erpify\Shared\I18n\Domain\Locale;

/**
 * The translated messages, by domain and key.
 */
interface MessageCatalogue
{
    /**
     * The message as `$locale` words it, or `null` when that language holds no entry for the key. An absent entry
     * is an answer and never the key itself, nor another language's wording: the caller owns the original text and
     * decides what a missing translation shows. `$arguments` fill the message's ICU placeholders, unescaped.
     *
     * @param array<string, int|string> $arguments
     */
    public function find(string $domain, string $key, Locale $locale, array $arguments = []): ?string;
}
