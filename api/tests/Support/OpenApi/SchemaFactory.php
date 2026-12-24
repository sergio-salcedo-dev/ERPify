<?php

declare(strict_types=1);

namespace Erpify\Tests\Support\OpenApi;

use BackedEnum;
use DateTimeInterface;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use stdClass;
use Symfony\Component\TypeInfo\Type;
use Symfony\Component\TypeInfo\Type\BackedEnumType;
use Symfony\Component\TypeInfo\Type\BuiltinType;
use Symfony\Component\TypeInfo\Type\CollectionType;
use Symfony\Component\TypeInfo\Type\EnumType;
use Symfony\Component\TypeInfo\Type\NullableType;
use Symfony\Component\TypeInfo\Type\ObjectType;
use Symfony\Component\TypeInfo\Type\UnionType;
use Symfony\Component\TypeInfo\TypeIdentifier;
use Symfony\Component\TypeInfo\TypeResolver\TypeResolver;

/**
 * Derives the JSON Schema of a wire DTO from the same facts the serializer reads: the declared type of each
 * public property, resolved through TypeInfo so a `list<string>` docblock counts, and — for a payload the
 * API maps a request into — the constructor default and the `#[Assert]` metadata that decide whether a member
 * may be left out.
 *
 * A class enters `components.schemas` under its short name. Two classes sharing one short name, or one class
 * asked for as both a response and a payload, would silently overwrite each other there, so both are refused.
 *
 * What it refuses rather than guesses: a property whose type says nothing about its members (a bare `array`,
 * `object`, an intersection), a non-backed enum (the serializer cannot write one) and, on a response, a
 * public accessor method — the object normalizer serializes `getX()`/`isX()`/`hasX()` as a member, so a
 * schema read off the properties alone would be missing it.
 *
 * @internal contract-generator support
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") one import per TypeInfo type it translates
 * @SuppressWarnings("PHPMD.ExcessiveClassComplexity") one small branch per type shape and per refusal
 */
final class SchemaFactory
{
    private const string REF_PREFIX = '#/components/schemas/';

    /** @var array<string, array<string, mixed>> */
    private array $components = [];

    /** @var array<string, string> component name → "<mode> <class>" that owns it */
    private array $owners = [];

    private readonly TypeResolver $typeResolver;

    public function __construct()
    {
        $this->typeResolver = TypeResolver::create();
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

        if ([] !== $required) {
            $schema['required'] = $required;
        }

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
        $type = $this->typeResolver->resolve($property);

        if ($type instanceof NullableType && (SchemaMode::Query === $mode || $constraints->forbidNull())) {
            $type = $type->getWrappedType();
        }

        try {
            return $constraints->applyTo($this->typeSchema($type, $mode));
        } catch (ContractDerivationFailed $contractDerivationFailed) {
            throw new ContractDerivationFailed(
                \sprintf(
                    '%s::$%s: %s',
                    $property->getDeclaringClass()->getName(),
                    $property->getName(),
                    $contractDerivationFailed->getMessage(),
                ),
                0,
                $contractDerivationFailed,
            );
        }
    }

    /**
     * A member may be left out of a payload when the denormalizer has something to put in its place — a
     * constructor default, or `null` for a nullable argument — and no constraint then refuses that value.
     */
    private function isRequired(ReflectionProperty $property, PayloadConstraints $constraints): bool
    {
        if ($constraints->forbidNull()) {
            return true;
        }

        if ($property->getType()?->allowsNull() ?? true) {
            return false;
        }

        foreach ($property->getDeclaringClass()->getConstructor()?->getParameters() ?? [] as $parameter) {
            if ($parameter->getName() === $property->getName()) {
                return !$parameter->isDefaultValueAvailable();
            }
        }

        return !$property->hasDefaultValue();
    }

    /**
     * @param Type<*> $type
     *
     * @return array<string, mixed>
     */
    private function typeSchema(Type $type, SchemaMode $mode): array
    {
        return match (true) {
            $type instanceof NullableType => $this->nullable($this->typeSchema($type->getWrappedType(), $mode)),
            $type instanceof UnionType => [
                'anyOf' => \array_map(fn (Type $member): array => $this->typeSchema($member, $mode), $type->getTypes()),
            ],
            $type instanceof CollectionType => $this->collectionSchema($type, $mode),
            $type instanceof BackedEnumType => $this->reference($type->getClassName(), $mode),
            $type instanceof EnumType => throw new ContractDerivationFailed(
                \sprintf('%s is not a backed enum, so it has no wire value.', $type->getClassName()),
            ),
            $type instanceof ObjectType => $this->classSchema($type->getClassName(), $mode),
            $type instanceof BuiltinType => $this->builtinSchema($type->getTypeIdentifier()),
            default => throw new ContractDerivationFailed(
                \sprintf('the type "%s" cannot be stated as a schema.', (string) $type),
            ),
        };
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    private function nullable(array $schema): array
    {
        if (\is_string($schema['type'] ?? null) && !isset($schema['enum'])) {
            return ['type' => [$schema['type'], 'null']] + $schema;
        }

        return ['anyOf' => [$schema, ['type' => 'null']]];
    }

    /**
     * @param CollectionType<*> $type
     *
     * @return array<string, mixed>
     */
    private function collectionSchema(CollectionType $type, SchemaMode $mode): array
    {
        $value = $type->getCollectionValueType();
        $key = $type->getCollectionKeyType();
        $anyValue = self::isBuiltin($value, TypeIdentifier::MIXED);

        if ($anyValue && $key instanceof UnionType) {
            // A bare PHP `array`: a JSON array or a JSON object, of anything.
            return ['type' => ['array', 'object']];
        }

        $valueSchema = $anyValue ? new stdClass() : $this->typeSchema($value, $mode);

        if ($type->isList() || self::isBuiltin($key, TypeIdentifier::INT)) {
            return ['type' => 'array', 'items' => $valueSchema];
        }

        if (self::isBuiltin($key, TypeIdentifier::STRING)) {
            return ['type' => 'object', 'additionalProperties' => $valueSchema];
        }

        throw new ContractDerivationFailed(
            \sprintf(
                'the collection "%s" names no key type, so it is neither a list nor a map. Say which in its docblock.',
                (string) $type,
            ),
        );
    }

    /**
     * @param Type<*> $type
     */
    private static function isBuiltin(Type $type, TypeIdentifier $identifier): bool
    {
        return $type instanceof BuiltinType && $identifier === $type->getTypeIdentifier();
    }

    /**
     * @param class-string $class
     *
     * @return array<string, mixed>
     */
    private function classSchema(string $class, SchemaMode $mode): array
    {
        if (\is_a($class, DateTimeInterface::class, true)) {
            return ['type' => 'string', 'format' => 'date-time'];
        }

        if ((new ReflectionClass($class))->isInternal()) {
            throw new ContractDerivationFailed(
                \sprintf('%s is a PHP built-in class with no declared wire shape.', $class),
            );
        }

        return $this->reference($class, $mode);
    }

    /**
     * @return array<string, mixed>
     */
    private function builtinSchema(TypeIdentifier $identifier): array
    {
        return match ($identifier) {
            TypeIdentifier::STRING => ['type' => 'string'],
            TypeIdentifier::INT => ['type' => 'integer'],
            TypeIdentifier::FLOAT => ['type' => 'number'],
            TypeIdentifier::BOOL, TypeIdentifier::TRUE, TypeIdentifier::FALSE => ['type' => 'boolean'],
            TypeIdentifier::NULL => ['type' => 'null'],
            default => throw new ContractDerivationFailed(
                \sprintf(
                    '"%s" says nothing about the value it holds. Give the property a docblock type.',
                    $identifier->value,
                ),
            ),
        };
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
