<?php

declare(strict_types=1);

namespace Erpify\Tests\Support\OpenApi;

use Erpify\Shared\Http\Infrastructure\Responder\BareResourceResponder;
use Erpify\Shared\Http\Infrastructure\Responder\ResourceResponder;
use Erpify\Shared\Http\Infrastructure\Responder\ResponderInterface;
use Erpify\Shared\Kernel\Application\Result;
use Erpify\Shared\Search\Infrastructure\Http\SearchResponder;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reads the answers an action can give from its syntax tree.
 *
 * The unit is the `return`. Every one of the action's must return an answer the reader recognises: a call to
 * a shared responder (its first argument typed by {@see ResourceTyper}, the responder deciding the envelope,
 * the status a constant), `Result::noContent()` or a bare `new Response(status: …)` for an answer with no
 * body, a variable this method assigned such an answer and did not then rewrite, or a call to a method of the
 * same class whose own returns all pass the same rule. One `return` that is anything else makes the whole
 * response underivable — a recognised answer on another branch does not redeem it.
 *
 * Refused by name, because each would otherwise document something the wire does not carry: a hand-built
 * `JsonResponse` or streamed body, a `Result` carrying an array literal, a status that is not a constant, a
 * body under 204, envelope keys handed to `respondCollection()` beside the resources, and one status answered
 * with two different bodies.
 *
 * What a derived shape still does not prove: that a listener leaves the response alone, anything about
 * headers, or an answer produced by a helper the class inherits or takes from a trait (that one is refused,
 * not read).
 *
 * @internal contract-generator support
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") one import per responder and per syntax node it tells apart
 * @SuppressWarnings("PHPMD.ExcessiveClassComplexity") one small branch per refusal
 */
final readonly class ResponseReader
{
    /** Methods that replace the body or the status of a response already built. */
    private const array REWRITES = [
        'setContent',
        'setStatusCode',
        'setData',
        'setJson',
        'setCallback',
        'setFile',
        'setChunks',
    ];

    public function __construct(private ResourceTyper $resourceTyper = new ResourceTyper())
    {
    }

    /**
     * @return list<ResponseShape> sorted by status
     */
    public function responses(ReflectionMethod $action): array
    {
        $byStatus = [];

        foreach ($this->answersOf(MethodScope::of($action), []) as $shape) {
            if (!($byStatus[$shape->status] ?? $shape)->sameBodyAs($shape)) {
                throw new ContractDerivationFailed(
                    \sprintf('status %d is answered with two different bodies', $shape->status),
                );
            }

            $byStatus[$shape->status] = $shape;
        }

        \ksort($byStatus);

        return \array_values($byStatus);
    }

    /**
     * @param list<string> $visiting the methods already being read, so a helper that calls itself ends
     *
     * @return non-empty-list<ResponseShape>
     */
    private function answersOf(MethodScope $scope, array $visiting): array
    {
        if (\in_array($scope->name(), $visiting, true)) {
            throw new ContractDerivationFailed(\sprintf('%s() answers through itself', $scope->name()));
        }

        $shapes = [];

        foreach ($scope->returned() as $returned) {
            \array_push($shapes, ...$this->answer($returned, $scope, [...$visiting, $scope->name()]));
        }

        return [] === $shapes
            ? throw new ContractDerivationFailed(\sprintf('%s() returns no answer', $scope->name()))
            : $shapes;
    }

    /**
     * @param list<string> $visiting
     *
     * @return list<ResponseShape>
     */
    private function answer(Expr $returned, MethodScope $scope, array $visiting): array
    {
        if ($returned instanceof Expr\Variable && \is_string($returned->name)) {
            return $this->held($returned->name, $scope, $visiting);
        }

        if ($returned instanceof Expr\New_) {
            return $this->bareResponse($returned, $scope);
        }

        $helper = $scope->ownMethodCalled($returned);

        if (null !== $helper) {
            return $this->answersOf(
                $scope->sibling($helper) ?? throw new ContractDerivationFailed(
                    \sprintf('the answer comes from %s(), which this class inherits or takes from a trait', $helper),
                ),
                $visiting,
            );
        }

        if ($returned instanceof Expr\MethodCall) {
            return $this->responderCall($returned, $scope);
        }

        throw new ContractDerivationFailed(
            \sprintf('%s() returns something that is not an answer built by a shared responder', $scope->name()),
        );
    }

    /**
     * A returned variable: every value the method gave it must be an answer, and nothing may then replace its
     * body or status.
     *
     * @param list<string> $visiting
     *
     * @return list<ResponseShape>
     */
    private function held(string $variable, MethodScope $scope, array $visiting): array
    {
        $rewrites = \array_intersect($scope->methodsCalledOn($variable), [...self::REWRITES, '{dynamic}']);

        if ([] !== $rewrites) {
            throw new ContractDerivationFailed(
                \sprintf('$%s is rewritten after it is built (%s)', $variable, \implode(', ', $rewrites)),
            );
        }

        $shapes = [];

        foreach ($scope->assignedTo($variable) as $assigned) {
            if ($assigned instanceof Expr\Variable) {
                throw new ContractDerivationFailed(\sprintf('$%s is a copy of another variable', $variable));
            }

            \array_push($shapes, ...$this->answer($assigned, $scope, $visiting));
        }

        return [] === $shapes
            ? throw new ContractDerivationFailed(
                \sprintf('$%s is returned by %s() but never assigned there', $variable, $scope->name()),
            )
            : $shapes;
    }

    /**
     * @return list<ResponseShape>
     */
    private function responderCall(Expr\MethodCall $call, MethodScope $scope): array
    {
        if ($call->isFirstClassCallable() || !$call->name instanceof Node\Identifier) {
            throw new ContractDerivationFailed('a responder is referred to, not called with its arguments');
        }

        $method = $call->name->toString();
        $arguments = $call->getArgs();
        $first = self::argument($arguments, 0, '') ?? throw new ContractDerivationFailed(
            'a responder is called with no positional first argument',
        );
        $responder = $scope->collaboratorType($call->var);

        if (ResponderInterface::class === $responder) {
            return $this->resultResponse($first, $scope);
        }

        [$kind, $statusPosition] = match ($responder . '::' . $method) {
            ResourceResponder::class . '::respond' => [ResponseKind::Single, 1],
            BareResourceResponder::class . '::respond' => [ResponseKind::Bare, null],
            ResourceResponder::class . '::respondCollection' => [ResponseKind::Collection, 2],
            SearchResponder::class . '::respond' => [ResponseKind::Page, null],
            default => throw new ContractDerivationFailed(
                \sprintf('the answer comes from %s::%s(), which is not a shared responder', $responder, $method),
            ),
        };

        if (ResponseKind::Collection === $kind && !self::isEmptyArray(self::argument($arguments, 1, 'meta'))) {
            throw new ContractDerivationFailed(
                'respondCollection() is handed envelope keys beside the resources, which no schema here states',
            );
        }

        $resources = $this->resourceTyper->resourcesOf($first, $kind, $scope);
        $status = null === $statusPosition ? null : self::argument($arguments, $statusPosition, 'status');
        $codes = $status instanceof Expr ? $this->statuses($status, $scope) : [Response::HTTP_OK];

        if (\in_array(Response::HTTP_NO_CONTENT, $codes, true)) {
            throw new ContractDerivationFailed('a body is answered under 204, which carries none');
        }

        return \array_map(
            static fn (int $code): ResponseShape => new ResponseShape($code, $kind, $resources),
            $codes,
        );
    }

    private static function isEmptyArray(?Expr $expression): bool
    {
        return !$expression instanceof Expr || ($expression instanceof Expr\Array_ && [] === $expression->items);
    }

    /**
     * The format-agnostic responder is handed a `Result`; only `Result::noContent()` says what the body is.
     *
     * @return list<ResponseShape>
     */
    private function resultResponse(Expr $result, MethodScope $scope): array
    {
        if (
            $result instanceof Expr\StaticCall
            && Result::class === $scope->className($result->class)
            && $result->name instanceof Node\Identifier
            && 'noContent' === $result->name->toString()
        ) {
            return [new ResponseShape(Result::STATUS_NO_CONTENT, ResponseKind::Empty)];
        }

        throw new ContractDerivationFailed('the body is a hand-assembled Result, not a resource DTO');
    }

    /**
     * `new Response(status: <constant>)` with no content: a status line and nothing else.
     *
     * @return list<ResponseShape>
     */
    private function bareResponse(Expr\New_ $new, MethodScope $scope): array
    {
        $arguments = $new->isFirstClassCallable() ? [] : $new->getArgs();
        $content = self::argument($arguments, 0, 'content');
        $status = self::argument($arguments, 1, 'status');
        $class = $new->class instanceof Node\Name ? $new->class->toString() : 'response';
        $hasContent = $content instanceof Expr
            && (!$content instanceof Expr\ConstFetch || 'null' !== $content->name->toLowerString());

        if (Response::class !== $class || !$status instanceof Expr || $hasContent) {
            throw new ContractDerivationFailed(
                \sprintf('the body is written straight into a %s, not through a resource DTO', $class),
            );
        }

        return \array_map(
            static fn (int $code): ResponseShape => new ResponseShape($code, ResponseKind::Empty),
            $this->statuses($status, $scope),
        );
    }

    /**
     * The argument at a position, or under a name; `''` for a name matches positionally only.
     *
     * @param array<Arg> $arguments
     */
    private static function argument(array $arguments, int $position, string $name): ?Expr
    {
        foreach ($arguments as $index => $argument) {
            $named = $argument->name?->toString();

            if (('' !== $name && $named === $name) || (null === $named && $index === $position)) {
                return $argument->value;
            }
        }

        return null;
    }

    /**
     * @return list<int>
     */
    private function statuses(Expr $expression, MethodScope $scope): array
    {
        if ($expression instanceof Expr\Ternary && $expression->if instanceof Expr) {
            return [...$this->statuses($expression->if, $scope), ...$this->statuses($expression->else, $scope)];
        }

        if ($expression instanceof Node\Scalar\Int_) {
            return [$expression->value];
        }

        if ($expression instanceof Expr\ClassConstFetch && $expression->name instanceof Node\Identifier) {
            // Read by reflection: a controller's own status constant is usually private.
            $value = (new ReflectionClass($scope->className($expression->class)))
                ->getConstant($expression->name->toString())
            ;

            if (\is_int($value)) {
                return [$value];
            }
        }

        throw new ContractDerivationFailed('the status is not an integer constant');
    }
}
