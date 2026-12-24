<?php

declare(strict_types=1);

namespace Erpify\Tests\Support\OpenApi;

use ReflectionAttribute;
use ReflectionProperty;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\Count;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Constraints\GreaterThan;
use Symfony\Component\Validator\Constraints\GreaterThanOrEqual;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\LessThan;
use Symfony\Component\Validator\Constraints\LessThanOrEqual;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Constraints\Positive;
use Symfony\Component\Validator\Constraints\PositiveOrZero;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Component\Validator\Constraints\Uuid;

/**
 * The `#[Assert]` attributes of one payload property, read for the part JSON Schema can state.
 *
 * Only constraints with an exact schema keyword are translated; every other one (a callback, an IBAN check,
 * a custom validator) is left out, so the schema is never stricter than the API and is usually looser.
 *
 * @internal contract-generator support
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") one import per constraint it translates
 */
final readonly class PayloadConstraints
{
    /**
     * @param list<Constraint> $constraints
     */
    private function __construct(private array $constraints)
    {
    }

    public static function none(): self
    {
        return new self([]);
    }

    public static function of(ReflectionProperty $property): self
    {
        return new self(\array_map(
            static fn (ReflectionAttribute $attribute): Constraint => $attribute->newInstance(),
            $property->getAttributes(Constraint::class, ReflectionAttribute::IS_INSTANCEOF),
        ));
    }

    public function forbidNull(): bool
    {
        return \array_any(
            $this->constraints,
            static fn (Constraint $constraint): bool => $constraint instanceof NotNull || (
                $constraint instanceof NotBlank
                && !$constraint->allowNull
            ),
        );
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    public function applyTo(array $schema): array
    {
        foreach ($this->constraints as $constraint) {
            $schema += $this->keywords($constraint, $schema['type'] ?? null);
        }

        return $schema;
    }

    /**
     * @return array<string, mixed>
     */
    private function keywords(Constraint $constraint, mixed $type): array
    {
        return match (true) {
            $constraint instanceof NotBlank => match ($type) {
                'string' => ['minLength' => 1],
                'array' => ['minItems' => 1],
                default => [],
            },
            $constraint instanceof Length => self::present(
                ['minLength' => $constraint->min, 'maxLength' => $constraint->max],
            ),
            $constraint instanceof Count => self::present(
                ['minItems' => $constraint->min, 'maxItems' => $constraint->max],
            ),
            $constraint instanceof Range => self::numeric(
                ['minimum' => $constraint->min, 'maximum' => $constraint->max],
            ),
            $constraint instanceof Uuid => ['format' => 'uuid'],
            $constraint instanceof Email => ['format' => 'email'],
            $constraint instanceof PositiveOrZero => ['minimum' => 0],
            $constraint instanceof Positive => ['exclusiveMinimum' => 0],
            $constraint instanceof GreaterThanOrEqual => self::numeric(['minimum' => $constraint->value]),
            $constraint instanceof GreaterThan => self::numeric(['exclusiveMinimum' => $constraint->value]),
            $constraint instanceof LessThanOrEqual => self::numeric(['maximum' => $constraint->value]),
            $constraint instanceof LessThan => self::numeric(['exclusiveMaximum' => $constraint->value]),
            $constraint instanceof Choice => \is_array($constraint->choices) && !$constraint->multiple
                ? ['enum' => \array_values($constraint->choices)]
                : [],
            default => [],
        };
    }

    /**
     * @param array<string, mixed> $keywords
     *
     * @return array<string, mixed>
     */
    private static function present(array $keywords): array
    {
        return \array_filter($keywords, static fn (mixed $value): bool => null !== $value);
    }

    /**
     * @param array<string, mixed> $keywords
     *
     * @return array<string, mixed>
     */
    private static function numeric(array $keywords): array
    {
        return \array_filter($keywords, static fn (mixed $value): bool => \is_int($value) || \is_float($value));
    }
}
