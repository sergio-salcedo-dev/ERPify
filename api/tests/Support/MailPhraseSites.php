<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

use PhpToken;
use RuntimeException;

/**
 * Every mail phrase a PHP source names, by key, with the names of the arguments it hands over: read from
 * `new MailPhrase('<key>', ['<name>' => …])`, the one way a phrase is built.
 *
 * It refuses what it cannot read — a key that is not a literal, a list of arguments that is not one — because a
 * phrase skipped here would look like a catalogue entry nothing uses.
 *
 * @internal test support
 */
final class MailPhraseSites
{
    /**
     * @return array<string, list<string>> argument names, sorted, by key
     */
    public static function in(string $source): array
    {
        $tokens = \array_values(\array_filter(
            PhpToken::tokenize($source),
            static fn (PhpToken $token): bool => !$token->isIgnorable(),
        ));
        $phrases = [];

        foreach ($tokens as $index => $token) {
            if ($token->is(T_NEW) && \str_ends_with(self::textAt($tokens, $index + 1), 'MailPhrase')) {
                $key = self::literalAt($tokens, $index + 3);
                $arguments = self::argumentsAt($tokens, $index + 4);

                if (($phrases[$key] ?? $arguments) !== $arguments) {
                    throw new RuntimeException(\sprintf('"%s" is named with two sets of arguments.', $key));
                }

                $phrases[$key] = $arguments;
            }
        }

        return $phrases;
    }

    /**
     * @param list<PhpToken> $tokens
     *
     * @return list<string>
     */
    private static function argumentsAt(array $tokens, int $index): array
    {
        if (')' === self::textAt($tokens, $index)) {
            return [];
        }

        if (',' !== self::textAt($tokens, $index) || '[' !== self::textAt($tokens, $index + 1)) {
            throw new RuntimeException('A mail phrase is named by one literal, and its arguments by a literal array.');
        }

        return self::keysOfTheArrayAt($tokens, $index + 1);
    }

    /**
     * @param list<PhpToken> $tokens
     *
     * @return list<string>
     */
    private static function keysOfTheArrayAt(array $tokens, int $index): array
    {
        $names = [];
        $depth = 0;

        for ($at = $index; isset($tokens[$at]); ++$at) {
            $text = $tokens[$at]->text;
            $depth += (int) \in_array($text, ['[', '('], true) - (int) \in_array($text, [']', ')'], true);

            if (0 === $depth) {
                break;
            }

            if (1 === $depth && \in_array($text, ['[', ','], true) && ']' !== self::textAt($tokens, $at + 1)) {
                $names[] = self::literalAt($tokens, $at + 1);

                if ('=>' !== self::textAt($tokens, $at + 2)) {
                    throw new RuntimeException('An argument of a mail phrase has no name.');
                }
            }
        }

        \sort($names);

        return $names;
    }

    /**
     * @param list<PhpToken> $tokens
     */
    private static function literalAt(array $tokens, int $index): string
    {
        $token = $tokens[$index] ?? null;

        if (!$token instanceof PhpToken || !$token->is(T_CONSTANT_ENCAPSED_STRING)) {
            throw new RuntimeException('A mail phrase is named by something that is not a literal: ' . $token?->text);
        }

        return \substr($token->text, 1, -1);
    }

    /**
     * @param list<PhpToken> $tokens
     */
    private static function textAt(array $tokens, int $index): string
    {
        return ($tokens[$index] ?? null)->text ?? '';
    }
}
