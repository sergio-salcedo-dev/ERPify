<?php

declare(strict_types=1);

namespace Erpify\Tests\Support\OpenApi;

use BackedEnum;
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
use Symfony\Component\Validator\Constraints\Positive;
use Symfony\Component\Validator\Constraints\PositiveOrZero;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Component\Validator\Constraints\Sequentially;
use Symfony\Component\Validator\Constraints\Uuid;
use Symfony\Component\Validator\Constraints\Valid;
use Symfony\Component\Validator\Validation;
use Throwable;

/**
 * The `#[Assert]` attributes of one payload property, read for the part JSON Schema can state.
 *
 * Only constraints with an exact schema keyword are translated, and only as far as the validator really goes:
 * every one of them passes `null`, so a closed set on a nullable member includes it, and whether a member may
 * be left out is asked of the validator itself. `Length` is translated whole because its validator measures
 * the empty string too. A constraint whose validator passes the empty string and has no exact keyword — a
 * pattern, an e-mail or UUID check beyond the `format` annotation — and every other one (a callback, an IBAN
 * check, a custom validator) is left out, so the schema is never stricter than the API and is usually looser.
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
        return new self(self::flatten(...\array_map(
            static fn (ReflectionAttribute $attribute): Constraint => $attribute->newInstance(),
            $property->getAttributes(Constraint::class, ReflectionAttribute::IS_INSTANCEOF),
        )));
    }

    /**
     * The floor of a payload none of whose members is required by name: one member when the API refuses `{}`, a
     * rule of the class itself, asked of the validator over the instance the denormalizer builds from `{}`. A class it
     * cannot build or validate that way counts as admitting it, the looser reading.
     *
     * @param class-string $class
     *
     * @return array{minProperties?: 1}
     */
    public static function floorOf(string $class): array
    {
        try {
            $validator = Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator();

            return 0 < \count($validator->validate(new $class())) ? ['minProperties' => 1] : [];
        } catch (Throwable) {
            return [];
        }
    }

    public function forbidNull(): bool
    {
        return $this->refuses(null);
    }

    /**
     * Whether validation rejects the value the denormalizer would put in place of an omitted member.
     *
     * Asked of the validator itself rather than re-stated here: `Count(min: 1)` refuses a default `[]` and
     * `Positive` a default `0`, and a list of such rules kept by hand would be the next thing to drift. A
     * constraint that cannot be run on a bare value — its validator needs a service, or the object the
     * member sits on — counts as not refusing, which leaves the member optional: the looser reading.
     */
    public function refuses(mixed $standIn): bool
    {
        if ([] === $this->constraints) {
            return false;
        }

        try {
            return 0 < \count(Validation::createValidator()->validate($standIn, $this->constraints));
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Whether the validator descends into the object, or the objects, the member holds.
     */
    public function cascade(): bool
    {
        return \array_any($this->constraints, static fn (Constraint $constraint): bool => $constraint instanceof Valid);
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    public function applyTo(array $schema): array
    {
        foreach ($this->constraints as $constraint) {
            foreach ($this->keywords($constraint, $schema) as $keyword => $value) {
                $schema[$keyword] = self::tighter($keyword, $schema[$keyword] ?? null, $value);
            }
        }

        return $schema;
    }

    /**
     * A `Sequentially` holds when every rule in it does; the order it runs them in is not something a schema states.
     *
     * @return list<Constraint>
     */
    private static function flatten(Constraint ...$constraints): array
    {
        $flat = [];

        foreach ($constraints as $constraint) {
            if ($constraint instanceof Sequentially) {
                $nested = \array_filter(
                    (array) $constraint->constraints,
                    static fn (mixed $inner): bool => $inner instanceof Constraint,
                );
                $flat = [...$flat, ...self::flatten(...\array_values($nested))];

                continue;
            }

            $flat[] = $constraint;
        }

        return $flat;
    }

    /**
     * Two constraints may bound one member; both hold, so the schema states the narrower bound.
     */
    private static function tighter(string $keyword, mixed $stated, mixed $bound): mixed
    {
        if (!\is_numeric($stated) || !\is_numeric($bound)) {
            return $stated ?? $bound;
        }

        return \str_contains(\strtolower($keyword), 'min') ? \max($stated, $bound) : \min($stated, $bound);
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    private function keywords(Constraint $constraint, array $schema): array
    {
        return match (true) {
            $constraint instanceof NotBlank => match ($schema['type'] ?? null) {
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
            $constraint instanceof Choice => self::choices($constraint, self::admitsNull($schema)),
            default => [],
        };
    }

    /**
     * The closed set of a `Choice`. Stated only when the constraint lists the values it ALLOWS for a single
     * value; `null` joins the set on a nullable member, because `Choice` lets it through.
     *
     * @return array<string, mixed>
     */
    private static function choices(Choice $choice, bool $nullable): array
    {
        if (!\is_array($choice->choices) || $choice->multiple || !$choice->match) {
            return [];
        }

        $values = [];

        foreach ($choice->choices as $value) {
            $value = $value instanceof BackedEnum ? $value->value : $value;

            if (!\is_scalar($value)) {
                throw new ContractDerivationFailed('a Choice lists a value that has no JSON spelling');
            }

            $values[] = $value;
        }

        return ['enum' => $nullable ? [...$values, null] : $values];
    }

    /**
     * @param array<string, mixed> $schema
     */
    private static function admitsNull(array $schema): bool
    {
        $alternatives = \is_array($schema['anyOf'] ?? null) ? $schema['anyOf'] : [$schema];

        return \array_any(
            $alternatives,
            static fn (mixed $alternative): bool => \is_array($alternative)
                && \in_array('null', (array) ($alternative['type'] ?? []), true),
        );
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
