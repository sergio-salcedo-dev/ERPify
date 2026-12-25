<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

/**
 * A PHP source as its significant tokens — whitespace, comments and docblocks dropped — so a sweep reading it
 * sees code and never the prose around it, with the few positional questions a call-shape sweep asks of them.
 *
 * @internal test support
 */
final readonly class SignificantPhpTokens
{
    /**
     * @var list<array{int, string, int}|string>
     */
    private array $tokens;

    public function __construct(string $source)
    {
        $this->tokens = \array_values(\array_filter(
            \token_get_all($source),
            static fn (array|string $token): bool => !\is_array($token)
                || !\in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
        ));
    }

    /**
     * @return list<int>
     */
    public function indices(): array
    {
        return \array_keys($this->tokens);
    }

    public function idAt(int $index): ?int
    {
        $token = $this->tokens[$index] ?? null;

        return \is_array($token) ? $token[0] : null;
    }

    public function textAt(int $index): string
    {
        $token = $this->tokens[$index] ?? '';

        return \is_array($token) ? $token[1] : $token;
    }

    /**
     * Whether `$index` is the `->` (or `?->`) of a method call: an operator, a name, then `(`.
     */
    public function isMethodCallAt(int $index): bool
    {
        return \in_array($this->idAt($index), [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true)
            && T_STRING === $this->idAt($index + 1)
            && '(' === $this->textAt($index + 2);
    }

    /**
     * Whether the name at `$index` spells `$class`, bare or qualified.
     */
    public function namesClassAt(int $index, string $class): bool
    {
        $name = \ltrim($this->textAt($index), '\\');

        return $class === $name || \str_ends_with($name, '\\' . $class);
    }

    /**
     * The index of the `)` closing the `(` at `$open`, or the token count when the source never closes it.
     */
    public function closingParenthesisOf(int $open): int
    {
        $depth = 0;
        $count = \count($this->tokens);

        for ($index = $open; $index < $count; ++$index) {
            $depth += match ($this->textAt($index)) {
                '(' => 1,
                ')' => -1,
                default => 0,
            };

            if (0 === $depth) {
                return $index;
            }
        }

        return $count;
    }

    /**
     * Where each argument of the call opened by the `(` at `$open` begins, one inside another call excluded.
     *
     * @return list<int>
     */
    public function argumentsAt(int $open): array
    {
        $close = $this->closingParenthesisOf($open);

        if ('(' !== $this->textAt($open) || $close === $open + 1) {
            return [];
        }

        $starts = [$open + 1];
        $depth = 0;

        for ($index = $open + 1; $index < $close - 1; ++$index) {
            $depth += $this->nestingAt($index);

            if (0 === $depth && ',' === $this->textAt($index)) {
                $starts[] = $index + 1;
            }
        }

        return $starts;
    }

    /**
     * The tokens of the argument that begins at `$start`, without those inside a parenthesis of its own.
     *
     * @return list<int>
     */
    public function ownTokensOfTheArgumentAt(int $start): array
    {
        $own = [];
        $depth = 0;

        for ($index = $start; '' !== $this->textAt($index); ++$index) {
            if ('(' === $this->textAt($index)) {
                $index = $this->closingParenthesisOf($index);

                continue;
            }

            $depth += $this->nestingAt($index);

            if ($depth < 0 || (0 === $depth && ',' === $this->textAt($index))) {
                break;
            }

            $own[] = $index;
        }

        return $own;
    }

    /**
     * The index of the name before the `(` that the token at `$index` sits in, or 0 when it sits in none.
     */
    public function calleeAt(int $index): int
    {
        $depth = 0;

        for ($cursor = $index - 1; $cursor > 0; --$cursor) {
            $depth -= $this->nestingAt($cursor);

            if ($depth < 0) {
                return $cursor - 1;
            }
        }

        return 0;
    }

    /**
     * The index of the nearest `function` keyword at or before `$index` that declares a NAMED function — a
     * closure's is followed by `(`, so it is passed over — or 0 when there is none.
     */
    public function enclosingFunctionAt(int $index): int
    {
        for ($cursor = $index; $cursor > 0; --$cursor) {
            if (T_FUNCTION === $this->idAt($cursor) && T_STRING === $this->idAt($cursor + 1)) {
                return $cursor;
            }
        }

        return 0;
    }

    private function nestingAt(int $index): int
    {
        return match ($this->textAt($index)) {
            '(', '[', '{' => 1,
            ')', ']', '}' => -1,
            default => 0,
        };
    }
}
