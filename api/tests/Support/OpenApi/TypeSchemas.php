<?php

declare(strict_types=1);

namespace Erpify\Tests\Support\OpenApi;

use Closure;
use DateTimeInterface;
use ReflectionClass;
use stdClass;
use Symfony\Component\TypeInfo\Type;
use Symfony\Component\TypeInfo\Type\ArrayShapeType;
use Symfony\Component\TypeInfo\Type\BackedEnumType;
use Symfony\Component\TypeInfo\Type\BuiltinType;
use Symfony\Component\TypeInfo\Type\CollectionType;
use Symfony\Component\TypeInfo\Type\EnumType;
use Symfony\Component\TypeInfo\Type\GenericType;
use Symfony\Component\TypeInfo\Type\NullableType;
use Symfony\Component\TypeInfo\Type\ObjectType;
use Symfony\Component\TypeInfo\Type\UnionType;
use Symfony\Component\TypeInfo\TypeIdentifier;
use Symfony\Component\Uid\AbstractUid;

/**
 * States one resolved PHP type as a JSON Schema node.
 *
 * It knows the shapes — a scalar, a nullable, a union, a list, a map, an array shape, an enum, the classes the
 * serializer writes as a single string — and hands every other class back to {@see SchemaFactory} through the
 * callback it is built with, which is where a DTO becomes a component.
 *
 * @internal contract-generator support
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") one import per TypeInfo type it translates
 */
final readonly class TypeSchemas
{
    /**
     * @param Closure(class-string, SchemaMode): array{'$ref': string} $reference states a DTO or an enum as a
     *                                                                            reference to its component
     */
    public function __construct(private Closure $reference)
    {
    }

    /**
     * @param Type<*> $type
     *
     * @return array<string, mixed>
     */
    public function of(Type $type, SchemaMode $mode): array
    {
        return match (true) {
            $type instanceof NullableType => $this->nullable($this->of($type->getWrappedType(), $mode)),
            $type instanceof UnionType => [
                'anyOf' => \array_map(fn (Type $member): array => $this->of($member, $mode), $type->getTypes()),
            ],
            $type instanceof CollectionType => $this->collectionSchema($type, $mode),
            $type instanceof BackedEnumType => ($this->reference)($type->getClassName(), $mode),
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
        if ($type instanceof ArrayShapeType) {
            return $this->shapeSchema($type, $mode);
        }

        $value = $type->getCollectionValueType();
        $key = $type->getCollectionKeyType();
        $anyValue = self::isBuiltin($value, TypeIdentifier::MIXED);

        if ($anyValue && $key instanceof UnionType) {
            return SchemaMode::Response === $mode
                ? throw new ContractDerivationFailed('a bare `array` says nothing about what it holds.')
                // What a client may send under a bare PHP `array`: a JSON array or a JSON object, of anything.
                : ['type' => ['array', 'object']];
        }

        $valueSchema = $anyValue ? new stdClass() : $this->of($value, $mode);

        if ($type->isList() || self::isBuiltin($key, TypeIdentifier::INT)) {
            return ['type' => 'array', 'items' => $valueSchema];
        }

        if (self::isBuiltin($key, TypeIdentifier::STRING)) {
            self::refuseAnArrayMapOnAResponse($type, $mode);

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
     * @param CollectionType<*> $type
     */
    private static function refuseAnArrayMapOnAResponse(CollectionType $type, SchemaMode $mode): void
    {
        $wrapped = $type->getWrappedType();
        $isArrayObject = $wrapped instanceof GenericType && $wrapped->getWrappedType() instanceof ObjectType;

        if (SchemaMode::Response === $mode && !$isArrayObject) {
            throw new ContractDerivationFailed(
                'a string-keyed PHP array is written `[]` when empty, not `{}`. Hold the map in an ArrayObject.',
            );
        }
    }

    /**
     * `array{seq: int, reason?: string}`: an object with exactly the members the shape names.
     *
     * @return array<string, mixed>
     */
    private function shapeSchema(ArrayShapeType $type, SchemaMode $mode): array
    {
        $properties = [];
        $required = [];

        foreach ($type->getShape() as $name => $member) {
            $properties[(string) $name] = $this->of($member['type'], $mode);

            if (!$member['optional']) {
                $required[] = (string) $name;
            }
        }

        $extra = $type->getExtraValueType();
        $schema = ['type' => 'object', 'properties' => [] === $properties ? new stdClass() : $properties];

        if ([] !== $required) {
            $schema['required'] = $required;
        }

        $schema['additionalProperties'] = match (true) {
            $type->isSealed() => false,
            $extra instanceof Type => $this->of($extra, $mode),
            default => true,
        };

        return $schema;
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
        $scalar = self::scalarClassSchema($class);

        if (null !== $scalar) {
            return $scalar;
        }

        $reflection = new ReflectionClass($class);

        if ($reflection->isInternal() || $reflection->isAbstract() || $reflection->isInterface()) {
            throw new ContractDerivationFailed(
                \sprintf('%s is not a concrete DTO, so it declares no wire shape.', $class),
            );
        }

        return ($this->reference)($class, $mode);
    }

    /**
     * The classes the serializer writes as one string rather than as an object.
     *
     * @return array<string, mixed>|null
     */
    public static function scalarClassSchema(string $class): ?array
    {
        return match (true) {
            \is_a($class, DateTimeInterface::class, true) => ['type' => 'string', 'format' => 'date-time'],
            \is_a($class, AbstractUid::class, true) => ['type' => 'string', 'format' => 'uuid'],
            default => null,
        };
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
}
