<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

/**
 * The tokens of a source by the method that encloses them. What no method encloses, constants and properties, goes
 * under {@see self::CLASS_BODY}, and what an anonymous class declares inside a method belongs to that method.
 *
 * @internal test support
 */
final class PhpMethodTokens
{
    public const string CLASS_BODY = 'class body';

    /**
     * @return array<string, list<int>>
     */
    public static function of(SignificantPhpTokens $tokens): array
    {
        $methods = [];
        $current = self::CLASS_BODY;
        $depth = 0;

        foreach ($tokens->indices() as $index) {
            $current = self::CLASS_BODY === $current ? self::declaredAt($tokens, $index) : $current;
            $methods[$current][] = $index;

            if (self::CLASS_BODY === $current) {
                continue;
            }

            $text = $tokens->textAt($index);
            $depth += match ($text) {
                '{', '${' => 1,
                '}' => -1,
                default => 0,
            };

            if (0 === $depth && \in_array($text, ['}', ';'], true)) {
                $current = self::CLASS_BODY;
            }
        }

        return $methods;
    }

    /** A method may be named with a reserved word and return by reference; a closure has no name before its `(`. */
    private static function declaredAt(SignificantPhpTokens $tokens, int $index): string
    {
        if (T_FUNCTION !== $tokens->idAt($index)) {
            return self::CLASS_BODY;
        }

        $name = '&' === $tokens->textAt($index + 1) ? $index + 2 : $index + 1;

        return '(' === $tokens->textAt($name + 1) ? $tokens->textAt($name) : self::CLASS_BODY;
    }
}
