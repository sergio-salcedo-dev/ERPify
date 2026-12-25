<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

use ReflectionClass;
use RuntimeException;
use Symfony\Component\Validator\Constraint;

/**
 * The constraints one class's source builds with `new`, in a body or inside an attribute, and what each says when its
 * messages are left alone.
 *
 * @internal test support
 */
final readonly class InlineConstraints
{
    /**
     * @param class-string $class
     */
    public function __construct(
        private SignificantPhpTokens $tokens,
        private string $class,
        private string $source,
    ) {
    }

    /**
     * The untouched messages of a constraint built with `new`. Those a caller replaces are listed too, which asks for
     * a translation nobody reads and hides none.
     *
     * @return list<string>
     */
    public function defaultsOfTheOneAt(int $index): array
    {
        $constraint = T_NEW === $this->tokens->idAt($index) ? $this->constraintNamedAt($index + 1) : null;

        if (null === $constraint) {
            return [];
        }

        foreach ($this->tokens->argumentsAt($index + 2) as $argument) {
            $this->refuseAnUnreadableArgumentAt($argument);
        }

        return \array_values(
            ConstraintMessages::messageOptionsOf((new ReflectionClass($constraint))->getDefaultProperties()),
        );
    }

    /**
     * @return class-string<Constraint>|null
     */
    private function constraintNamedAt(int $index): ?string
    {
        $name = $this->tokens->textAt($index);
        $shortName = \substr('\\' . $name, (int) \strrpos('\\' . $name, '\\') + 1);
        $candidates = [
            'Symfony\Component\Validator\Constraints\\' . $shortName,
            ...PhpConstantExpression::classesNamed($name, $this->class, $this->source),
        ];

        foreach ($candidates as $candidate) {
            if (\is_subclass_of($candidate, Constraint::class)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * A constraint takes its sentence by name or it is not read: nothing here says which of its positional arguments
     * is one, and an array of options is a second way to give it. A call inside the argument answers for itself.
     */
    private function refuseAnUnreadableArgumentAt(int $start): void
    {
        $isNamed = ':' === $this->tokens->textAt($start + 1);

        foreach ($this->tokens->ownTokensOfTheArgumentAt($start) as $index) {
            $isText = \in_array($this->tokens->idAt($index), [T_CONSTANT_ENCAPSED_STRING, T_DOUBLE_COLON], true);
            $isOption = 1 === \preg_match('/message[\'"]$/i', $this->tokens->textAt($index))
                && T_DOUBLE_ARROW === $this->tokens->idAt($index + 1);

            if ($isOption || ($isText && !$isNamed)) {
                throw new RuntimeException(
                    $this->class . ' builds a constraint with a text that is not a named argument.',
                );
            }
        }
    }
}
