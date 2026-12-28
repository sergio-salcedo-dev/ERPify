<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

/**
 * The texts a run of tokens spells: each string, with whatever is concatenated to it. A `Name::class` reads as the
 * class's full name when it is one of the owned entities, and any other expression as {@see self::UNKNOWN}.
 *
 * @internal test support
 */
final readonly class PhpTextUnits
{
    public const string UNKNOWN = '{}';

    /** The tokens of a variable, a property or a constant. A call or a condition is none, and ends the text. */
    private const array OF_AN_EXPRESSION = [
        T_VARIABLE, T_STRING, T_STATIC, T_CLASS, T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_CURLY_OPEN,
    ];

    public function __construct(private SignificantPhpTokens $tokens, private OwnedEntityNames $entities)
    {
    }

    /**
     * @param list<int> $indices
     *
     * @return array<int, string> the text, by the token it begins at
     */
    public function in(array $indices): array
    {
        $units = [];
        $text = '';
        $start = null;
        $last = 0;

        foreach ($indices as $index) {
            $class = $this->entities->classAt($this->tokens, $index);
            $piece = $class ?? $this->stringAt($index);

            if (null === $piece) {
                continue;
            }

            $between = null === $start ? null : $this->between($last, $index);

            if (null === $between) {
                $units = $this->with($units, $start, $text, $last);
                $start = $index;
                $text = '';
                $between = $this->isAlone($index - 1, -1) ? '' : self::UNKNOWN;
            }

            $text .= $between . $piece;
            $last = null === $class ? $index : $index + 2;
        }

        return $this->with($units, $start, $text, $last);
    }

    /**
     * @param array<int, string> $units
     *
     * @return array<int, string>
     */
    private function with(array $units, ?int $start, string $text, int $last): array
    {
        return null === $start
            ? $units
            : $units + [$start => $text . ($this->isAlone($last + 1, 1) ? '' : self::UNKNOWN)];
    }

    /** Whether nothing is concatenated or interpolated on the side of a text that begins at `$index`. */
    private function isAlone(int $index, int $towards): bool
    {
        $beside = '"' === $this->tokens->textAt($index) ? $index + $towards : $index;

        return '.' !== $this->tokens->textAt($beside)
            && !\in_array($this->tokens->idAt($beside), [T_VARIABLE, T_CURLY_OPEN], true)
            && '}' !== $this->tokens->textAt($beside);
    }

    private function stringAt(int $index): ?string
    {
        $text = $this->tokens->textAt($index);

        return match ($this->tokens->idAt($index)) {
            T_CONSTANT_ENCAPSED_STRING => $this->read(\substr($text, 1, -1), '"' === $text[0]),
            T_ENCAPSED_AND_WHITESPACE => $this->read($text, true),
            default => null,
        };
    }

    /** Between double quotes a line break may be written `\n`, and a backslash is written twice in either. */
    private function read(string $text, bool $isInterpreted): string
    {
        $broken = $isInterpreted ? (string) \preg_replace('/(?<!\\\)\\\[nrtvf]/', ' ', $text) : $text;

        return \str_replace('\\\\', '\\', $broken);
    }

    /** What stands between two strings: nothing, an expression, or `null` when no concatenation joins them. */
    private function between(int $from, int $to): ?string
    {
        $text = '';

        for ($index = $from + 1; $index < $to; ++$index) {
            $joins = \in_array($this->tokens->textAt($index), ['.', '"'], true)
                || \in_array($this->tokens->idAt($index), [T_START_HEREDOC, T_END_HEREDOC], true);

            if ($joins) {
                continue;
            }

            $text = self::UNKNOWN;

            if (
                '}' !== $this->tokens->textAt($index)
                && !\in_array($this->tokens->idAt($index), self::OF_AN_EXPRESSION, true)
            ) {
                return null;
            }
        }

        return $text;
    }
}
