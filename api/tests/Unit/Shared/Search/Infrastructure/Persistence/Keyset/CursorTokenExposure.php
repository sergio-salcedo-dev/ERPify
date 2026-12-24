<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Search\Infrastructure\Persistence\Keyset;

use JsonException;
use SodiumException;

/**
 * What a reader of a URL could recover from a cursor token without the key: the spellings of a boundary value
 * that survive a reversible encoding, and whether the token as a whole is an encoded position.
 *
 * @internal test support
 */
final class CursorTokenExposure
{
    private const array BASE64_VARIANTS = [
        SODIUM_BASE64_VARIANT_ORIGINAL,
        SODIUM_BASE64_VARIANT_ORIGINAL_NO_PADDING,
        SODIUM_BASE64_VARIANT_URLSAFE,
        SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING,
    ];

    /**
     * The value as written, percent-encoded, in hexadecimal and in base64 — the last at each of the three
     * byte alignments it can take inside a longer encoded document, since base64 groups bytes in threes and
     * a value's spelling depends on where in a group it starts.
     *
     * @return list<non-empty-string>
     */
    public static function spellingsOf(string $value): array
    {
        $hex = \bin2hex($value);
        $spellings = [$value, \rawurlencode($value), \urlencode($value), $hex, \strtoupper($hex)];

        foreach (self::BASE64_VARIANTS as $variant) {
            for ($lead = 0; $lead < 3; ++$lead) {
                $spellings[] = self::alignedCore(\sodium_bin2base64(\str_repeat('x', $lead) . $value, $variant), $lead);
            }
        }

        return \array_values(\array_unique(\array_filter(
            $spellings,
            static fn (string $spelling): bool => \strlen($spelling) >= 8,
        )));
    }

    /**
     * True when the token, or any `.`-separated part of it, is base64 of a JSON document carrying `values` —
     * a position anybody can read.
     */
    public static function readsAsAPosition(string $token): bool
    {
        foreach ([$token, ...\explode('.', $token)] as $candidate) {
            foreach (self::BASE64_VARIANTS as $variant) {
                try {
                    $decoded = \json_decode(\sodium_base642bin($candidate, $variant), true, 16, JSON_THROW_ON_ERROR);
                } catch (JsonException|SodiumException) {
                    continue;
                }

                if (\is_array($decoded) && \array_key_exists('values', $decoded)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The characters of an encoding that depend on the value alone: the group shared with the lead bytes is
     * dropped from the front, and the last group — which depends on what follows the value — and any padding
     * from the back.
     */
    private static function alignedCore(string $encoded, int $lead): string
    {
        $core = \rtrim($encoded, '=');
        $core = \substr($core, 0 === $lead ? 0 : 4);

        return \substr($core, 0, \max(0, \intdiv(\strlen($core), 4) * 4 - 4));
    }
}
