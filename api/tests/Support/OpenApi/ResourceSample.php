<?php

declare(strict_types=1);

namespace Erpify\Tests\Support\OpenApi;

use ArrayObject;
use ReflectionClass;
use Symfony\Component\TypeInfo\Type;
use Symfony\Component\TypeInfo\Type\BackedEnumType;
use Symfony\Component\TypeInfo\Type\BuiltinType;
use Symfony\Component\TypeInfo\Type\CollectionType;
use Symfony\Component\TypeInfo\Type\GenericType;
use Symfony\Component\TypeInfo\Type\NullableType;
use Symfony\Component\TypeInfo\Type\ObjectType;
use Symfony\Component\TypeInfo\Type\UnionType;
use Symfony\Component\TypeInfo\TypeIdentifier;
use Symfony\Component\TypeInfo\TypeResolver\TypeResolver;

/**
 * Builds a real instance of a DTO, with one non-null value of the declared type in every constructor
 * argument, so a test can push it through the serializer and look at what comes out.
 *
 * @internal contract-generator support
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") one import per TypeInfo type it gives a value for
 */
final readonly class ResourceSample
{
    /**
     * @param class-string $class
     */
    public function of(string $class): object
    {
        $typeResolver = TypeResolver::create();
        $arguments = [];

        foreach ((new ReflectionClass($class))->getConstructor()?->getParameters() ?? [] as $parameter) {
            $arguments[] = $this->valueOf($typeResolver->resolve($parameter));
        }

        return new $class(...$arguments);
    }

    /**
     * @param Type<*> $type
     */
    private function valueOf(Type $type): mixed
    {
        return match (true) {
            $type instanceof NullableType => $this->valueOf($type->getWrappedType()),
            $type instanceof UnionType => $this->valueOf(\array_first($type->getTypes()) ?? Type::string()),
            $type instanceof CollectionType => $this->collectionOf($type),
            $type instanceof BackedEnumType => \array_first($type->getClassName()::cases()),
            $type instanceof ObjectType => $this->of($type->getClassName()),
            $type instanceof BuiltinType => match ($type->getTypeIdentifier()) {
                TypeIdentifier::INT => 1,
                TypeIdentifier::FLOAT => 1.5,
                TypeIdentifier::BOOL, TypeIdentifier::TRUE => true,
                TypeIdentifier::FALSE => false,
                default => 'x',
            },
            default => 'x',
        };
    }

    /**
     * A list of one value, or a one-entry map — an `ArrayObject` when the property is declared as one.
     *
     * @param CollectionType<*> $type
     */
    private function collectionOf(CollectionType $type): mixed
    {
        $value = $this->valueOf($type->getCollectionValueType());

        if ($type->isList()) {
            return [$value];
        }

        return $type->getWrappedType() instanceof GenericType ? new ArrayObject(['key' => $value]) : ['key' => $value];
    }
}
