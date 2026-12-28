<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

/**
 * What one argument of a call names: an owned table, something else, or something nobody can read.
 *
 * @internal test support
 */
final readonly class OwnedArgument
{
    private const array A_CLASS_NAME = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED];

    /**
     * @param array<string, string> $owned the table by each name a call may give it: itself, or its entity's
     */
    public function __construct(
        private SignificantPhpTokens $tokens,
        private OwnedEntityNames $entities,
        private array $owned,
    ) {
    }

    /**
     * @return string|null the owned table, `''` for a class or a string that is not one, `null` when it cannot be read
     */
    public function tableAt(int $argument): ?string
    {
        $literal = $this->literalAt($argument);

        if (null !== $literal) {
            return $this->owned[\str_replace('\\\\', '\\', $literal)] ?? '';
        }

        $isAClass = \in_array($this->tokens->idAt($argument), self::A_CLASS_NAME, true)
            && !\in_array($this->tokens->textAt($argument), ['self', 'parent'], true)
            && T_CLASS === $this->tokens->idAt($argument + 2)
            && $this->endsAt($argument + 3);

        return $isAClass ? $this->owned[$this->entities->classAt($this->tokens, $argument) ?? ''] ?? '' : null;
    }

    public function literalAt(int $argument): ?string
    {
        return T_CONSTANT_ENCAPSED_STRING === $this->tokens->idAt($argument) && $this->endsAt($argument + 1)
            ? \substr($this->tokens->textAt($argument), 1, -1)
            : null;
    }

    private function endsAt(int $index): bool
    {
        return \in_array($this->tokens->textAt($index), [',', ')'], true);
    }
}
