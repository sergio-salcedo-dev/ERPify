<?php

declare(strict_types=1);

namespace Erpify\Tests\Support\OpenApi;

use Erpify\Shared\Search\Domain\Page;
use PhpParser\Node;
use PhpParser\Node\Expr;
use ReflectionMethod;
use Symfony\Component\TypeInfo\Type;
use Symfony\Component\TypeInfo\Type\CollectionType;
use Symfony\Component\TypeInfo\Type\GenericType;
use Symfony\Component\TypeInfo\Type\NullableType;
use Symfony\Component\TypeInfo\Type\ObjectType;
use Symfony\Component\TypeInfo\Type\UnionType;
use Symfony\Component\TypeInfo\TypeResolver\TypeResolver;
use Throwable;

/**
 * Names the resource DTO an expression handed to a responder evaluates to.
 *
 * An expression has a type only when the code declares one: a `new`, a call whose method declares its return
 * (docblock generics included, so `Page<BankListResource>` and `list<SessionResource>` count), a variable
 * its own method assigned one of those exactly once, or an `array_map` over an arrow function returning one.
 * Anything else is refused — inferring it would be guessing.
 *
 * @internal contract-generator support
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") one import per syntax node and per TypeInfo type it reads
 */
final readonly class ResourceTyper
{
    private TypeResolver $typeResolver;

    public function __construct()
    {
        $this->typeResolver = TypeResolver::create();
    }

    /**
     * @return non-empty-list<class-string> one class, or the sorted members of a union
     */
    public function resourcesOf(Expr $expression, ResponseKind $kind, MethodScope $scope): array
    {
        $type = $this->typeOf($expression, $scope);
        $carried = match ($kind) {
            ResponseKind::Page => $this->pageItemType($type),
            ResponseKind::Collection => $type instanceof CollectionType ? $type->getCollectionValueType() : null,
            default => $type,
        };
        $isUnion = $carried instanceof UnionType && !$carried instanceof NullableType;
        $members = $isUnion ? $carried->getTypes() : [$carried];
        $resources = [];

        foreach ($members as $member) {
            if (!$member instanceof ObjectType || !\class_exists($member->getClassName())) {
                $resources = [];

                break;
            }

            $resources[] = $member->getClassName();
        }

        if ([] === $resources) {
            throw new ContractDerivationFailed(
                \sprintf('what a responder is handed is typed "%s", which names no resource DTO', (string) $type),
            );
        }

        \sort($resources);

        return $resources;
    }

    /**
     * @return Type<*>
     */
    private function typeOf(Expr $expression, MethodScope $scope): Type
    {
        $type = match (true) {
            $expression instanceof Expr\New_ => $this->instantiated($expression),
            $expression instanceof Expr\MethodCall => $this->returned(
                $scope->collaboratorType($expression->var),
                $expression->name,
            ),
            $expression instanceof Expr\StaticCall => $this->returned(
                $scope->className($expression->class),
                $expression->name,
            ),
            $expression instanceof Expr\Variable && \is_string($expression->name) => $this->typeOf(
                $this->soleAssignment($expression->name, $scope),
                $scope,
            ),
            $expression instanceof Expr\FuncCall => $this->mapped($expression, $scope),
            default => null,
        };

        return $type ?? throw new ContractDerivationFailed(
            'what a responder is handed is not a mapper call, a `new`, or a variable assigned one of them once',
        );
    }

    /**
     * A variable has a type only when its method assigned it exactly once. A parameter was assigned by a
     * caller, and typing it from a like-named variable elsewhere would be a guess.
     */
    private function soleAssignment(string $variable, MethodScope $scope): Expr
    {
        $assigned = $scope->assignedTo($variable);
        $only = \array_first($assigned);

        if (1 !== \count($assigned) || !$only instanceof Expr) {
            throw new ContractDerivationFailed(
                \sprintf('$%s is not assigned exactly once in %s()', $variable, $scope->name()),
            );
        }

        return $only;
    }

    /**
     * @return Type<*>|null
     */
    private function instantiated(Expr\New_ $new): ?Type
    {
        $class = $new->class instanceof Node\Name ? $new->class->toString() : '';

        return \class_exists($class) ? Type::object($class) : null;
    }

    /**
     * @return Type<*>|null
     */
    private function returned(string $class, Node $method): ?Type
    {
        if (!$method instanceof Node\Identifier || !\method_exists($class, $method->toString())) {
            return null;
        }

        try {
            return $this->typeResolver->resolve(new ReflectionMethod($class, $method->toString()));
        } catch (Throwable $throwable) {
            throw new ContractDerivationFailed(
                \sprintf('%s::%s() declares no return type that can be read', $class, $method->toString()),
                0,
                $throwable,
            );
        }
    }

    /**
     * `array_map(fn (…) => <typed expression>, …)` is a list of what the arrow function returns.
     *
     * @return Type<*>|null
     */
    private function mapped(Expr\FuncCall $call, MethodScope $scope): ?Type
    {
        $callback = \array_first($call->getArgs())?->value;

        if (
            !$call->name instanceof Node\Name
            || 'array_map' !== $call->name->toLowerString()
            || !$callback instanceof Expr\ArrowFunction
        ) {
            return null;
        }

        return Type::list($this->typeOf($callback->expr, $scope));
    }

    /**
     * `T` of a `Page<T>`.
     *
     * @param Type<*> $type
     *
     * @return Type<*>|null
     */
    private function pageItemType(Type $type): ?Type
    {
        if (!$type instanceof GenericType) {
            return null;
        }

        $wrapped = $type->getWrappedType();

        return $wrapped instanceof ObjectType && Page::class === $wrapped->getClassName()
            ? \array_first($type->getVariableTypes())
            : null;
    }
}
