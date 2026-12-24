<?php

declare(strict_types=1);

namespace Erpify\Tests\Support\OpenApi;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Return_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;

/**
 * One method of a controller as syntax, with the class that declares it, so an expression can be asked what
 * it refers to.
 *
 * Everything is answered inside this one method. A variable means what this method assigned to it, never what
 * a like-named variable holds in another method — a helper's parameter has no assignment here and is refused
 * rather than typed from elsewhere. Code inside a closure or an arrow function is not this method's own and
 * is left out of its returns and its assignments.
 *
 * @internal contract-generator support
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") one import per syntax node it tells apart
 */
final readonly class MethodScope
{
    /**
     * @param ReflectionClass<object>    $class
     * @param array<string, ClassMethod> $declared every method the class file declares, by name
     */
    private function __construct(
        private ReflectionClass $class,
        private array $declared,
        private ClassMethod $method,
    ) {
    }

    public static function of(ReflectionMethod $action): self
    {
        $class = $action->getDeclaringClass();
        $file = $class->getFileName();
        $code = false === $file ? false : \file_get_contents($file);

        if (false === $code) {
            throw new ContractDerivationFailed(\sprintf('%s has no source file to read', $class->getName()));
        }

        $tree = (new NodeTraverser(new NameResolver()))->traverse(
            (new ParserFactory())->createForHostVersion()->parse($code) ?? [],
        );
        $declared = [];

        foreach ((new NodeFinder())->findInstanceOf($tree, ClassMethod::class) as $node) {
            $declared[$node->name->toString()] = $node;
        }

        $method = $declared[$action->getName()] ?? throw new ContractDerivationFailed(
            \sprintf('%s::%s() is not declared in its own file', $class->getName(), $action->getName()),
        );

        return new self($class, $declared, $method);
    }

    public function name(): string
    {
        return $this->method->name->toString();
    }

    /**
     * Another method the same class file declares; null for one inherited or brought in by a trait.
     */
    public function sibling(string $name): ?self
    {
        return isset($this->declared[$name]) ? new self($this->class, $this->declared, $this->declared[$name]) : null;
    }

    /**
     * What every `return` of this method returns.
     *
     * @return list<Expr>
     */
    public function returned(): array
    {
        $expressions = [];

        foreach ($this->own(Return_::class) as $return) {
            $expressions[] = $return->expr ?? throw new ContractDerivationFailed(
                \sprintf('%s() returns nothing on one path', $this->name()),
            );
        }

        return $expressions;
    }

    /**
     * Every expression this method assigns to `$<name>`; empty for a parameter.
     *
     * @return list<Expr>
     */
    public function assignedTo(string $name): array
    {
        $expressions = [];

        foreach ($this->own(Expr\Assign::class) as $assign) {
            if ($assign->var instanceof Expr\Variable && $assign->var->name === $name) {
                $expressions[] = $assign->expr;
            }
        }

        return $expressions;
    }

    /**
     * The names of the methods called directly on `$<name>` — `$response->setContent(…)`, not
     * `$response->headers->set(…)`.
     *
     * @return list<string>
     */
    public function methodsCalledOn(string $name): array
    {
        $names = [];

        foreach ($this->own(Expr\MethodCall::class) as $call) {
            if ($call->var instanceof Expr\Variable && $call->var->name === $name) {
                $names[] = $call->name instanceof Node\Identifier ? $call->name->toString() : '{dynamic}';
            }
        }

        return $names;
    }

    /**
     * The declared type of `$this-><property>`.
     */
    public function collaboratorType(Expr $expression): string
    {
        if (
            $expression instanceof Expr\PropertyFetch
            && self::isThis($expression->var)
            && $expression->name instanceof Node\Identifier
            && $this->class->hasProperty($expression->name->toString())
        ) {
            $type = $this->class->getProperty($expression->name->toString())->getType();

            if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
                return $type->getName();
            }
        }

        throw new ContractDerivationFailed(
            'a call is made on something other than an injected, class-typed collaborator',
        );
    }

    /**
     * @return class-string
     */
    public function className(Node $node): string
    {
        if (!$node instanceof Node\Name) {
            throw new ContractDerivationFailed('a static call names its class dynamically');
        }

        $name = \in_array($node->toLowerString(), ['self', 'static'], true)
            ? $this->class->getName()
            : $node->toString();

        return \class_exists($name) || \interface_exists($name)
            ? $name
            : throw new ContractDerivationFailed(\sprintf('%s is not a loadable class', $name));
    }

    /**
     * The method of this class a call reaches — `$this->name(…)`, `self::name(…)` or `static::name(…)` — or
     * null when the call goes anywhere else.
     */
    public function ownMethodCalled(Expr $call): ?string
    {
        $name = match (true) {
            $call instanceof Expr\MethodCall && self::isThis($call->var) => $call->name,
            $call instanceof Expr\StaticCall
                && $call->class instanceof Node\Name
                && \in_array($call->class->toLowerString(), ['self', 'static'], true) => $call->name,
            default => null,
        };

        return $name instanceof Node\Identifier ? $name->toString() : null;
    }

    private static function isThis(Expr $expression): bool
    {
        return $expression instanceof Expr\Variable && 'this' === $expression->name;
    }

    /**
     * The nodes of one class in this method's own body, skipping whatever a closure or an arrow function holds.
     *
     * @template T of Node
     *
     * @param class-string<T> $class
     *
     * @return list<T>
     */
    private function own(string $class): array
    {
        $found = [];
        $pending = $this->method->stmts ?? [];

        while ([] !== $pending) {
            $node = \array_pop($pending);

            if ($node instanceof $class) {
                $found[] = $node;
            }

            if ($node instanceof FunctionLike) {
                continue;
            }

            foreach ($node->getSubNodeNames() as $name) {
                foreach (self::nodesIn($node->{$name}) as $child) {
                    $pending[] = $child;
                }
            }
        }

        // Source order, so a diagnostic names the first offender a reader meets.
        \usort(
            $found,
            static fn (Node $left, Node $right): int => $left->getStartFilePos() <=> $right->getStartFilePos(),
        );

        return $found;
    }

    /**
     * @return list<Node>
     */
    private static function nodesIn(mixed $value): array
    {
        if ($value instanceof Node) {
            return [$value];
        }

        return \is_array($value)
            ? \array_values(\array_filter($value, static fn (mixed $item): bool => $item instanceof Node))
            : [];
    }
}
