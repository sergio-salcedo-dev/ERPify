<?php

declare(strict_types=1);

namespace Erpify\Tests\Support\OpenApi;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use Symfony\Component\HttpFoundation\Response;

/**
 * The syntax an action's answer can come from — the action and the methods of its class it calls — together
 * with the class that declares them, so an expression can be asked what it refers to.
 *
 * @internal contract-generator support
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") one import per syntax node it tells apart
 */
final readonly class ActionScope
{
    private NodeFinder $finder;

    /**
     * @param ReflectionClass<object> $class
     * @param list<ClassMethod>       $methods
     */
    private function __construct(private ReflectionClass $class, private array $methods)
    {
        $this->finder = new NodeFinder();
    }

    /**
     * The scope of one action: itself and the methods of its own class it reaches through `$this->…()`,
     * transitively.
     */
    public static function of(ReflectionMethod $action): self
    {
        $class = $action->getDeclaringClass();
        $file = $class->getFileName();
        $code = false === $file ? false : \file_get_contents($file);

        if (false === $code) {
            throw new ContractDerivationFailed(\sprintf('%s has no source file to read', $class->getName()));
        }

        $finder = new NodeFinder();
        $tree = (new NodeTraverser(new NameResolver()))->traverse(
            (new ParserFactory())->createForHostVersion()->parse($code) ?? [],
        );
        $declared = [];

        foreach ($finder->findInstanceOf($tree, ClassMethod::class) as $node) {
            $declared[$node->name->toString()] = $node;
        }

        $reached = [];
        $pending = [$action->getName()];

        while ([] !== $pending) {
            $name = \array_pop($pending);
            $node = $declared[$name] ?? null;

            if (isset($reached[$name]) || !$node instanceof ClassMethod) {
                continue;
            }

            $reached[$name] = $node;
            \array_push($pending, ...self::ownMethodsCalledIn($node, $finder));
        }

        return new self($class, \array_values($reached));
    }

    /**
     * @return list<string> the names in every `$this->name(…)` call of one method
     */
    private static function ownMethodsCalledIn(ClassMethod $method, NodeFinder $finder): array
    {
        $names = [];

        foreach ($finder->findInstanceOf([$method], Expr\MethodCall::class) as $call) {
            if (
                $call->var instanceof Expr\Variable
                && 'this' === $call->var->name
                && $call->name instanceof Node\Identifier
            ) {
                $names[] = $call->name->toString();
            }
        }

        return $names;
    }

    /**
     * Every expression that builds a response: a call on an injected collaborator named like a responder
     * method, and every `new` of the framework's `Response` family.
     *
     * @return list<Expr\MethodCall|Expr\New_>
     */
    public function answers(): array
    {
        $answers = [];

        $candidates = $this->finder->find(
            $this->methods,
            static fn (Node $node): bool => $node instanceof Expr\MethodCall || $node instanceof Expr\New_,
        );

        foreach ($candidates as $node) {
            if (
                $node instanceof Expr\New_
                && $node->class instanceof Node\Name
                && \is_a($node->class->toString(), Response::class, true)
            ) {
                $answers[] = $node;
            }

            if ($node instanceof Expr\MethodCall && $this->isResponderCall($node)) {
                $answers[] = $node;
            }
        }

        return $answers;
    }

    /**
     * The declared type of `$this-><property>`.
     */
    public function collaboratorType(Expr $expression): string
    {
        if (
            $expression instanceof Expr\PropertyFetch
            && $expression->var instanceof Expr\Variable
            && 'this' === $expression->var->name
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

    public function className(Node $node): string
    {
        if (!$node instanceof Node\Name) {
            throw new ContractDerivationFailed('a static call names its class dynamically');
        }

        return \in_array($node->toLowerString(), ['self', 'static'], true)
            ? $this->class->getName()
            : $node->toString();
    }

    /**
     * The one expression ever assigned to `$<name>` in scope.
     */
    public function assignedTo(string $name): Expr
    {
        $assignments = $this->finder->find(
            $this->methods,
            static fn (Node $node): bool => $node instanceof Expr\Assign
                && $node->var instanceof Expr\Variable
                && $node->var->name === $name,
        );

        $assignment = \array_first($assignments);

        if (1 !== \count($assignments) || !$assignment instanceof Expr\Assign) {
            throw new ContractDerivationFailed(\sprintf('$%s is not assigned exactly once', $name));
        }

        return $assignment->expr;
    }

    private function isResponderCall(Expr\MethodCall $call): bool
    {
        try {
            $type = $this->collaboratorType($call->var);
        } catch (ContractDerivationFailed) {
            return false;
        }

        return \str_ends_with($type, 'Responder') || \str_ends_with($type, 'ResponderInterface');
    }
}
