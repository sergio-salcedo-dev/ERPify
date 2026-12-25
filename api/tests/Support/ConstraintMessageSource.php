<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

use ReflectionClass;
use RuntimeException;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

/**
 * The sentences one class's source gives a validation failure. A spelling it cannot read is refused, so that a
 * sentence is never skipped in silence; what it does not see is listed in {@see ConstraintMessages}.
 *
 * @internal test support
 */
final readonly class ConstraintMessageSource
{
    /** What is handed on as a message without stating one, spelled exactly: it was read where it was stated. */
    private const array PASSED_ON = ['$violation->getMessage()', '$violation->getMessageTemplate()'];

    /** The callee whose `message` is a sentence already written, not one it is written from. */
    private const string ENTRY = 'ProblemViolation';

    /** What raises a denormalizer's refusal, its sentence first. */
    private const string HINT_FACTORY = 'createForUnexpectedDataType';

    private SignificantPhpTokens $tokens;

    private InlineConstraints $inlineConstraints;

    /**
     * @param class-string $class  resolves `self::` and the names of the file
     * @param string       $source the class's own source
     */
    public function __construct(private string $class, private string $source)
    {
        $this->tokens = new SignificantPhpTokens($source);
        $this->inlineConstraints = new InlineConstraints($this->tokens, $class, $source);
    }

    /**
     * The first argument of `buildViolation()` and `addViolation()`, the template of a violation built by hand, every
     * `…message:` argument given to a constraint, and the defaults of a constraint built with `new`. A validator
     * hands on what its constraint states, so where one writes `$constraint->…message` its constraint's sentences are
     * read instead.
     *
     * @return list<string>
     */
    public function sentences(): array
    {
        if (!\str_contains($this->source, 'Symfony\Component\Validator\\')) {
            return [];
        }

        $isValidator = \is_subclass_of($this->class, ConstraintValidator::class);
        $sentences = $isValidator ? $this->statedByTheConstraintOf($this->class) : [];

        foreach ($this->tokens->indices() as $index) {
            $this->refuseAnAssignedMessageAt($index);
            $sentences = [...$sentences, ...$this->inlineConstraints->defaultsOfTheOneAt($index)];
            $start = $this->messageStartAt($index);

            if (null === $start || $this->isPassedOnAt($start, $isValidator)) {
                continue;
            }

            $sentences[] = $this->sentenceAt($start);
        }

        return $sentences;
    }

    /**
     * What a denormalizer of the class says when it refuses a value: the argument resolver hands it on as a hint, and
     * a hint is looked up by its own words.
     *
     * @return list<string>
     */
    public function hints(): array
    {
        $hints = [];

        foreach ($this->tokens->indices() as $index) {
            if (
                self::HINT_FACTORY === $this->tokens->textAt($index)
                && T_DOUBLE_COLON === $this->tokens->idAt($index - 1)
            ) {
                $hints[] = $this->sentenceAt($index + 2);
            }
        }

        return $hints;
    }

    /**
     * Where the message begins, when `$index` opens an argument that is one.
     */
    private function messageStartAt(int $index): ?int
    {
        if ($this->isNamedMessageAt($index)) {
            return $index + 2;
        }

        if (T_NEW === $this->tokens->idAt($index)) {
            return $this->tokens->namesClassAt($index + 1, 'ConstraintViolation')
                ? $this->templateOfTheViolationAt($index + 2)
                : null;
        }

        $method = $this->tokens->isMethodCallAt($index) ? $this->tokens->textAt($index + 1) : '';
        $isMessage = 'buildViolation' === $method
            || ('addViolation' === $method && ')' !== $this->tokens->textAt($index + 3));

        return $isMessage ? $index + 3 : null;
    }

    private function isNamedMessageAt(int $index): bool
    {
        return T_STRING === $this->tokens->idAt($index)
            && 1 === \preg_match('/message(?:Template)?$/i', $this->tokens->textAt($index))
            && ':' === $this->tokens->textAt($index + 1)
            && \in_array($this->tokens->textAt($index - 1), ['(', ','], true)
            && !$this->isAlreadyWrittenAt($index);
    }

    /**
     * Whether the named argument at `$index` is a sentence with its placeholders already filled: that of an entry, or
     * the `message` of a violation, which states beside it the one it was written from.
     */
    private function isAlreadyWrittenAt(int $index): bool
    {
        $callee = $this->tokens->calleeAt($index);

        return $this->tokens->namesClassAt($callee, self::ENTRY)
            || (
                'message' === $this->tokens->textAt($index)
                && $this->tokens->namesClassAt($callee, 'ConstraintViolation')
            );
    }

    /**
     * Where the second argument of the violation opened at `$open` begins, or `null` when it is named: a named
     * argument is met on its own.
     */
    private function templateOfTheViolationAt(int $open): ?int
    {
        $template = $this->tokens->argumentsAt($open)[1] ?? null;

        return null !== $template && ':' !== $this->tokens->textAt($template + 1) ? $template : null;
    }

    private function sentenceAt(int $start): string
    {
        return PhpConstantExpression::valueAt($this->tokens, $start, $this->class, $this->source)
            ?? throw new RuntimeException(\sprintf(
                '%s writes a validation message that is neither a quoted literal nor a class constant.',
                $this->class,
            ));
    }

    private function isPassedOnAt(int $start, bool $isValidator): bool
    {
        $expression = '';

        for ($index = $start; $index < $start + 5; ++$index) {
            $expression .= $this->tokens->textAt($index);
        }

        return \in_array($expression, self::PASSED_ON, true)
            || ($isValidator && 1 === \preg_match('/^\$constraint->\w*message[,)]/i', $expression));
    }

    /**
     * A message set on a constraint after it was built is stated nowhere this looks. `$this->message` is a constraint
     * writing its own, whose default is read.
     */
    private function refuseAnAssignedMessageAt(int $index): void
    {
        if (
            T_OBJECT_OPERATOR === $this->tokens->idAt($index)
            && 1 === \preg_match('/message$/i', $this->tokens->textAt($index + 1))
            && '=' === $this->tokens->textAt($index + 2)
            && '$this' !== $this->tokens->textAt($index - 1)
        ) {
            throw new RuntimeException($this->class . ' sets a message on a constraint: give it as a named argument.');
        }
    }

    /**
     * @param class-string<ConstraintValidator> $validator
     *
     * @return non-empty-list<string>
     */
    private function statedByTheConstraintOf(string $validator): array
    {
        $constraint = \substr($validator, 0, -\strlen('Validator'));

        if (!\is_subclass_of($constraint, Constraint::class)) {
            throw new RuntimeException($validator . ' validates a constraint this cannot find by name.');
        }

        $reflection = new ReflectionClass($constraint);
        $messages = \array_values(ConstraintMessages::messageOptionsOf([
            ...$reflection->getConstants(),
            ...$reflection->getDefaultProperties(),
        ]));

        return [] !== $messages ? $messages : throw new RuntimeException($constraint . ' states no message.');
    }
}
