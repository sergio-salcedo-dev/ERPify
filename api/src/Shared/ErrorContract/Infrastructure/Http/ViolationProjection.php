<?php

declare(strict_types=1);

namespace Erpify\Shared\ErrorContract\Infrastructure\Http;

use Erpify\Shared\ErrorContract\Application\ProblemViolation;
use Stringable;
use Symfony\Component\Validator\ConstraintViolationInterface;

/**
 * The framework's violations as the entries of a problem.
 *
 * A violation holds the value it refused, and its parameters may too. An entry takes neither: of the parameters it
 * keeps only those the constraint's own sentence names, so no translation can show what the English does not.
 */
final class ViolationProjection
{
    /**
     * What the argument resolver says of a denormalization error that carries no expected types. It tells the
     * reader nothing, which is the only case where the hint is worth preferring.
     *
     * Duplicates a literal of `RequestPayloadValueResolver` (symfony/http-kernel): if upstream rephrases it, the
     * preference stops matching, and the hint scenarios in `validation_violations.feature` and `search.feature` red.
     */
    private const string UNINFORMATIVE_TEMPLATE = 'This value was of an unexpected type.';

    /**
     * How `BackedEnumNormalizer` (symfony/serializer) opens the one hint that reaches a client here, before the
     * admissible values. It arrives already written out, so the values are cut from it to be said in another
     * language; a hint that opens otherwise has no template.
     */
    private const string ENUM_HINT_OPENING = 'The data must be one of the following values: ';

    /**
     * What an entry is about when the violation names no field, as one of a scalar root does unless its caller gives
     * `Validator::ensure()` a `propertyPath`: the wire never carries an empty field.
     */
    private const string FIELD_FALLBACK = 'value';

    /**
     * @param iterable<ConstraintViolationInterface> $violations
     *
     * @return list<ProblemViolation>
     */
    public static function of(iterable $violations): array
    {
        $entries = [];

        foreach ($violations as $violation) {
            $entries[] = self::entryOf($violation);
        }

        return $entries;
    }

    private static function entryOf(ConstraintViolationInterface $violation): ProblemViolation
    {
        $field = '' !== $violation->getPropertyPath() ? $violation->getPropertyPath() : self::FIELD_FALLBACK;
        $code = $violation->getCode() ?? '';
        $hint = self::usableHintOf($violation);

        if (null !== $hint) {
            return self::entryOfHint($field, $hint, $code);
        }

        return new ProblemViolation(
            field: $field,
            message: (string) $violation->getMessage(),
            code: $code,
            template: $violation->getMessageTemplate(),
            arguments: self::argumentsNamedIn($violation->getMessageTemplate(), $violation->getParameters()),
            count: $violation->getPlural(),
        );
    }

    private static function entryOfHint(string $field, string $hint, string $code): ProblemViolation
    {
        return \str_starts_with($hint, self::ENUM_HINT_OPENING)
            ? new ProblemViolation(
                field: $field,
                message: $hint,
                code: $code,
                template: self::ENUM_HINT_OPENING . '{{ choices }}',
                arguments: ['{{ choices }}' => \substr($hint, \strlen(self::ENUM_HINT_OPENING))],
            )
            : new ProblemViolation(field: $field, message: $hint, code: $code);
    }

    /**
     * When a value has the right type but is not an admissible one — a query parameter naming a backed-enum case
     * that does not exist — the argument resolver has no expected types to interpolate: the message says nothing,
     * while the sentence a client can act on is handed over in the `hint` parameter.
     *
     * The hint is never a general override, because it is not a wire-safe channel: the same denormalizer marks as
     * user-presentable a sibling message that names the target class. Where the resolver had expected types it also
     * had something to say, so the rendered message wins. Even then the hint is an open set — any denormalizer can
     * throw with no expected types and a user-presentable message — so one carrying a backslash (the mark of a
     * namespaced name, which no sentence written for a client has) is dropped in favour of the template.
     */
    private static function usableHintOf(ConstraintViolationInterface $violation): ?string
    {
        $hint = $violation->getParameters()['hint'] ?? null;

        return self::UNINFORMATIVE_TEMPLATE === $violation->getMessageTemplate()
            && \is_string($hint)
            && '' !== $hint
            && !\str_contains($hint, '\\')
                ? $hint
                : null;
    }

    /**
     * @param array<array-key, mixed> $parameters
     *
     * @return array<string, string>
     */
    private static function argumentsNamedIn(string $template, array $parameters): array
    {
        $arguments = [];

        foreach ($parameters as $placeholder => $value) {
            $isNamed = \is_string($placeholder) && '' !== $placeholder && \str_contains($template, $placeholder);

            if ($isNamed && (\is_scalar($value) || $value instanceof Stringable)) {
                $arguments[$placeholder] = (string) $value;
            }
        }

        return $arguments;
    }
}
