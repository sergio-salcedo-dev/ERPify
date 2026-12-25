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
     * decides what a missing translation shows. `$arguments` fill the message as they are, unescaped.
     *
     * @param array<string, int|string> $arguments by placeholder, as the entry spells it
     * @param int|null                  $count     picks the singular or the plural of an entry that has both
     */
    public function find(
        string $domain,
        string $key,
        Locale $locale,
        array $arguments = [],
        ?int $count = null,
    ): ?string;
}
