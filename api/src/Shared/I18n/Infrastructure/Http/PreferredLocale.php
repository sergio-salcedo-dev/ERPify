<?php

declare(strict_types=1);

namespace Erpify\Shared\I18n\Infrastructure\Http;

use Erpify\Shared\I18n\Domain\Locale;
use Symfony\Component\HttpFoundation\Request;

/**
 * The supported language a request's `Accept-Language` asks for most, and the source language when it asks for
 * none: no header, a wildcard, only unsupported languages, or something that is not a language list.
 */
final readonly class PreferredLocale
{
    /**
     * A browser sends well under a tenth of this. The header is parsed before anything has authenticated its
     * sender, so its length may not decide how much work that is.
     */
    private const int MAX_HEADER_BYTES = 1024;

    public function of(Request $request): Locale
    {
        if (\strlen((string) $request->headers->get('Accept-Language')) > self::MAX_HEADER_BYTES) {
            return Locale::source();
        }

        // Asked for the best of a list, the framework answers the first of it when none matches.
        $supported = [Locale::source()->value, ...\array_column(Locale::cases(), 'value')];

        return Locale::tryFrom((string) $request->getPreferredLanguage($supported)) ?? Locale::source();
    }
}
