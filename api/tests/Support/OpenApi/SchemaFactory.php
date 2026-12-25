<?php

declare(strict_types=1);

namespace Erpify\Tests\Support\OpenApi;

use BackedEnum;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use stdClass;
use Symfony\Component\TypeInfo\Type;
use Symfony\Component\TypeInfo\Type\CollectionType;
use Symfony\Component\TypeInfo\Type\EnumType;
use Symfony\Component\TypeInfo\Type\NullableType;
use Symfony\Component\TypeInfo\Type\ObjectType;
use Symfony\Component\TypeInfo\Type\UnionType;
use Symfony\Component\TypeInfo\TypeResolver\TypeResolver;
use Throwable;

/**
 * Derives the JSON Schema of a wire DTO from the same facts the serializer reads: the declared type of each
 * public property, resolved through TypeInfo so a `list<string>` docblock counts, and — for a payload the
 * API maps a request into — the constructor default and the `#[Assert]` metadata that decide whether a member
 * may be left out.
 *
 * A class enters `components.schemas` under its short name. Two classes sharing one short name, or one class
 * asked for as both a response and a payload, would silently overwrite each other there, so both are refused.
 *
 * What it refuses rather than guesses:
 *
 *  - a property with no type, or one that says nothing about its members (`object`, an intersection, an
 *    `array<Foo>` that names no key type), and a non-backed enum, which the serializer cannot write;
 *  - on a response, a bare `array` (a payload may carry one: a client can send a JSON array or object of
 *    anything, and that is what the schema then says), a string-keyed PHP array (written `[]` when empty,
 *    so it is not the object a schema would promise — an `ArrayObject` is), and a public accessor method,
 *    which the object normalizer serializes as a member no property list carries;
 *  - on a payload, a nested DTO the validator never descends into;
 *  - a class named like one of the shared hand-written schemas.
 *
 * @internal contract-generator support
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") reflection, the TypeInfo types a refusal names, the collaborators
 */
final class SchemaFactory
{
    private const string REF_PREFIX = '#/components/schemas/';

    /** @var array<string, array<string, mixed>> */
    private array $components = [];

    /** @var array<string, string> component name → "<mode> <class>" that owns it */
    private array $owners = [];

    private readonly TypeResolver $typeResolver;

    private readonly TypeSchemas $typeSchemas;

    public function __construct()
    {
        $this->typeResolver = TypeResolver::create();
        $this->typeSchemas = new TypeSchemas($this->reference(...));
    }

    /**
     * @param class-string $class
     *
     * @return array{'$ref': string}
     */
    public function response(string $class): array
    {
        return $this->reference($class, SchemaMode::Response);
    }

    /**
     * @param class-string $class
     *
     * @return array{'$ref': string}
     */
    public function payload(string $class, SchemaMode $mode = SchemaMode::StrictPayload): array
    {
        return $this->reference($class, $mode);
    }

    /**
     * One entry per public property of a query DTO, in declaration order.
     *
     * @param class-string $class
     *
     * @return list<array{name: string, required: bool, schema: array<string, mixed>}>
     */
    public function members(string $class): array
    {
        $members = [];

        foreach ($this->wireProperties(new ReflectionClass($class)) as $property) {
            $constraints = PayloadConstraints::of($property);
            $members[] = [
                'name' => $property->getName(),
                'required' => $this->isRequired($property, $constraints),
                'schema' => $this->propertySchema($property, SchemaMode::Query, $constraints),
            ];
        }

        return $members;
    }

    /**
     * @return array<string, array<string, mixed>> sorted by component name
     */
    public function components(): array
    {
        $components = $this->components;
        \ksort($components);

        return $components;
    }

    /**
     * @param class-string $class
     *
     * @return array{'$ref': string}
     */
    private function reference(string $class, SchemaMode $mode): array
    {
        $reflection = new ReflectionClass($class);
        $name = $reflection->getShortName();
        $owner = ($reflection->isEnum() ? 'enum' : $mode->name) . ' ' . $class;

        if (\in_array($name, SharedSchemas::NAMES, true)) {
            throw new ContractDerivationFailed(
                \sprintf('%s would replace the shared "%s" schema. Rename the class.', $class, $name),
            );
        }

        if (isset($this->owners[$name]) && $this->owners[$name] !== $owner) {
            throw new ContractDerivationFailed(
                \sprintf(
                    'Schema name "%s" is claimed twice: by %s and by %s.'
                    . ' Component names are short class names, so one of the two has to be renamed.',
                    $name,
                    $this->owners[$name],
                    $owner,
                ),
            );
        }

        if (!isset($this->owners[$name])) {
            $this->owners[$name] = $owner;
            // Reserved before it is built, so a type that refers to itself terminates.
            $this->components[$name] = [];
            $this->components[$name] = $reflection->isEnum()
                ? $this->enumSchema($class)
                : $this->objectSchema($reflection, $mode);
        }

        return ['$ref' => self::REF_PREFIX . $name];
    }

    /**
     * @param ReflectionClass<object> $class
     *
     * @return array<string, mixed>
     */
    private function objectSchema(ReflectionClass $class, SchemaMode $mode): array
    {
        if (SchemaMode::Response === $mode) {
            $this->refuseAccessors($class);
        }

        $properties = [];
        $required = [];

        foreach ($this->wireProperties($class) as $property) {
            $constraints = SchemaMode::Response === $mode ? PayloadConstraints::none() : PayloadConstraints::of(
                $property,
            );
            $properties[$property->getName()] = $this->propertySchema($property, $mode, $constraints);

            if (SchemaMode::Response === $mode || $this->isRequired($property, $constraints)) {
                $required[] = $property->getName();
            }
        }

        $schema = ['type' => 'object', 'properties' => [] === $properties ? new stdClass() : $properties];

        $schema += [] === $required
            ? PayloadConstraints::floorOf($class->getName())
            : ['required' => $required];

        if (!$mode->admitsUnknownMembers()) {
            $schema['additionalProperties'] = false;
        }

        return $schema;
    }

    /**
     * @param ReflectionClass<object> $class
     *
     * @return list<ReflectionProperty>
     */
    private function wireProperties(ReflectionClass $class): array
    {
        return \array_values(\array_filter(
            $class->getProperties(ReflectionProperty::IS_PUBLIC),
            static fn (ReflectionProperty $property): bool => !$property->isStatic(),
        ));
    }

    /**
     * @param ReflectionClass<object> $class
     */
    private function refuseAccessors(ReflectionClass $class): void
    {
        foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isStatic() || 0 !== $method->getNumberOfRequiredParameters()) {
                continue;
            }

            if (1 === \preg_match('/^(get|is|has|can)[A-Z]/', $method->getName())) {
                throw new ContractDerivationFailed(
                    \sprintf(
                        '%s::%s() is a public accessor: the object normalizer serializes it as a member, and'
                        . ' a schema read off the properties would not carry it. Expose it as a property or rename it.',
                        $class->getName(),
                        $method->getName(),
                    ),
                );
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function propertySchema(
        ReflectionProperty $property,
        SchemaMode $mode,
        PayloadConstraints $constraints,
    ): array {
        try {
            $type = $this->typeResolver->resolve($property);

            if ($type instanceof NullableType && (SchemaMode::Query === $mode || $constraints->forbidNull())) {
                $type = $type->getWrappedType();
            }

            if (SchemaMode::Response !== $mode) {
                $this->refuseUnvalidatedDto($type, $constraints);
            }

            return $constraints->applyTo($this->typeSchemas->of($type, $mode));
        } catch (Throwable $throwable) {
            throw new ContractDerivationFailed(
                \sprintf(
                    '%s::$%s: %s',
                    $property->getDeclaringClass()->getName(),
                    $property->getName(),
                    $throwable->getMessage(),
                ),
                0,
                $throwable,
            );
        }
    }

    /**
     * A member may be left out of a payload when the denormalizer has something to put in its place — a
     * constructor default, or `null` for a nullable argument — and no constraint then refuses that value.
     */
    private function isRequired(ReflectionProperty $property, PayloadConstraints $constraints): bool
    {
        foreach ($property->getDeclaringClass()->getConstructor()?->getParameters() ?? [] as $parameter) {
            if ($parameter->getName() === $property->getName() && $parameter->isDefaultValueAvailable()) {
                return $constraints->refuses($parameter->getDefaultValue());
            }
        }

        if ($property->getType()?->allowsNull() ?? true) {
            return $constraints->refuses(null);
        }

        return !$property->hasDefaultValue() || $constraints->refuses($property->getDefaultValue());
    }

    /**
     * The validator does not descend into an object unless `#[Assert\Valid]` says so. A nested payload DTO
     * without it would be documented with constraints nothing enforces, so it is refused instead.
     *
     * @param Type<*> $type
     */
    private function refuseUnvalidatedDto(Type $type, PayloadConstraints $constraints): void
    {
        $members = match (true) {
            $type instanceof NullableType => [$type->getWrappedType()],
            $type instanceof UnionType => $type->getTypes(),
            $type instanceof CollectionType => [$type->getCollectionValueType()],
            default => [],
        };

        foreach ($members as $member) {
            $this->refuseUnvalidatedDto($member, $constraints);
        }

        if (
            $type instanceof ObjectType
            && !$type instanceof EnumType
            && !$constraints->cascade()
            && null === TypeSchemas::scalarClassSchema($type->getClassName())
        ) {
            throw new ContractDerivationFailed(
                \sprintf(
                    'it holds %s without #[Assert\Valid], so the constraints that DTO declares never run.',
                    $type->getClassName(),
                ),
            );
        }
    }

    /**
     * @param class-string $class
     *
     * @return array<string, mixed>
     */
    private function enumSchema(string $class): array
    {
        if (!\is_a($class, BackedEnum::class, true)) {
            throw new ContractDerivationFailed(\sprintf('%s is not a backed enum, so it has no wire value.', $class));
        }

        $values = \array_map(static fn (BackedEnum $case): int|string => $case->value, $class::cases());

        return [
            'type' => \is_int(\array_first($values)) ? 'integer' : 'string',
            'enum' => $values,
        ];
    }
}
