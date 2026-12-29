<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

/**
 * The text of each `where(self::NAME)` and `andWhere(self::NAME)` whose NAME is a private constant of the one class a
 * source declares, written as one literal. Any other spelling has no text here, so it goes on being a condition nobody
 * can read: another class's constant, `static::`, one that is not private or not declared in the source, one built
 * from pieces, and any at all where a second class could be the one `self` means.
 *
 * @internal test support
 */
final readonly class ConditionsInAConstant
{
    /** What may stand between `const` and the name. */
    private const string TYPE = 'string';

    /** @var array<string, string> the literal of each constant, by name */
    private array $literals;

    public function __construct(private SignificantPhpTokens $tokens)
    {
        $literals = [];
        $classes = 0;

        foreach ($tokens->indices() as $index) {
            $declaresAClass = \in_array($tokens->idAt($index), [T_CLASS, T_TRAIT, T_INTERFACE, T_ENUM], true)
                && T_DOUBLE_COLON !== $tokens->idAt($index - 1);
            $classes += $declaresAClass ? 1 : 0;
            $literals += $this->declaredAt($index);
        }

        $this->literals = 1 === $classes ? $literals : [];
    }

    /**
     * @param array<int, string> $calls the method each call names, by where the name is
     *
     * @return array<int, string> the text, by the token its argument begins at
     */
    public function in(array $calls): array
    {
        $texts = [];

        foreach ($calls as $call => $name) {
            $argument = $call + 2;
            $text = $this->literals[$this->tokens->textAt($argument + 2)] ?? null;

            if (
                null !== $text
                && \in_array($name, ['where', 'andWhere'], true)
                && 'self' === $this->tokens->textAt($argument)
                && T_DOUBLE_COLON === $this->tokens->idAt($argument + 1)
                && ')' === $this->tokens->textAt($argument + 3)
            ) {
                $texts[$argument] = $text;
            }
        }

        return $texts;
    }

    /**
     * @return array<string, string> the constant the `const` at `$index` declares, when it is one this class reads
     */
    private function declaredAt(int $index): array
    {
        if (T_CONST !== $this->tokens->idAt($index) || T_PRIVATE !== $this->tokens->idAt($index - 1)) {
            return [];
        }

        $isTyped = self::TYPE === $this->tokens->textAt($index + 1) && '=' !== $this->tokens->textAt($index + 2);
        $name = $index + ($isTyped ? 2 : 1);
        $literal = $this->tokens->textAt($name + 2);

        return '=' === $this->tokens->textAt($name + 1)
            && T_CONSTANT_ENCAPSED_STRING === $this->tokens->idAt($name + 2)
            && ';' === $this->tokens->textAt($name + 3)
            && !\str_contains($literal, '\\')
                ? [$this->tokens->textAt($name) => \substr($literal, 1, -1)]
                : [];
    }
}
