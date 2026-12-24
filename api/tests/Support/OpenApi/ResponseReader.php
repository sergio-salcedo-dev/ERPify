<?php

declare(strict_types=1);

namespace Erpify\Tests\Support\OpenApi;

use Erpify\Shared\Http\Infrastructure\Responder\ResourceResponder;
use Erpify\Shared\Http\Infrastructure\Responder\ResponderInterface;
use Erpify\Shared\Kernel\Application\Result;
use Erpify\Shared\Search\Infrastructure\Http\SearchResponder;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reads the answers an action can give from its syntax tree.
 *
 * Each call to a shared responder is an answer: its first argument is typed by {@see ResourceTyper}, the
 * responder decides the envelope, and its status argument is a constant. `Result::noContent()` and a bare
 * `new Response(status: …)` are an answer with no body. An answer built any other way — a hand-assembled
 * `JsonResponse`, a streamed body, a `Result` carrying an array literal — is refused, and so is a status that
 * is not a constant, or one status answered with two different bodies.
 *
 * What a derived shape does not prove: that every path through the action returns it, that no listener
 * rewrites the response afterwards, or anything about headers.
 *
 * @internal contract-generator support
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") one import per responder and per syntax node it tells apart
 */
final readonly class ResponseReader
{
    private const string UNKNOWN_ANSWER = 'an answer is produced by an expression the reader does not know';

    public function __construct(private ResourceTyper $resourceTyper = new ResourceTyper())
    {
    }

    /**
     * @return list<ResponseShape> sorted by status
     */
    public function responses(ReflectionMethod $action): array
    {
        $scope = ActionScope::of($action);
        $byStatus = [];

        foreach ($scope->answers() as $node) {
            foreach ($this->shapesOf($node, $scope) as $shape) {
                if (!($byStatus[$shape->status] ?? $shape)->sameBodyAs($shape)) {
                    throw new ContractDerivationFailed(
                        \sprintf('status %d is answered with two different bodies', $shape->status),
                    );
                }

                $byStatus[$shape->status] = $shape;
            }
        }

        if ([] === $byStatus) {
            throw new ContractDerivationFailed('no call to a shared responder was found in the action');
        }

        \ksort($byStatus);

        return \array_values($byStatus);
    }

    /**
     * @return list<ResponseShape>
     */
    private function shapesOf(Expr\MethodCall|Expr\New_ $answer, ActionScope $scope): array
    {
        if ($answer instanceof Expr\New_) {
            return $this->bareResponse($answer);
        }

        $arguments = $answer->getArgs();
        $first = \array_first($arguments)?->value;

        if (!$first instanceof Expr || !$answer->name instanceof Node\Identifier) {
            throw new ContractDerivationFailed(self::UNKNOWN_ANSWER);
        }

        $responder = $scope->collaboratorType($answer->var);

        if (ResponderInterface::class === $responder) {
            return $this->resultResponse($first, $scope);
        }

        [$kind, $statusPosition] = match ($responder . '::' . $answer->name->toString()) {
            ResourceResponder::class . '::respond' => [ResponseKind::Single, 1],
            ResourceResponder::class . '::respondCollection' => [ResponseKind::Collection, 2],
            SearchResponder::class . '::respond' => [ResponseKind::Page, null],
            default => throw new ContractDerivationFailed(self::UNKNOWN_ANSWER),
        };

        $resources = $this->resourceTyper->resourcesOf($first, $kind, $scope);
        $status = null === $statusPosition ? null : self::argument($arguments, $statusPosition, 'status');

        return \array_map(
            static fn (int $code): ResponseShape => new ResponseShape($code, $kind, $resources),
            $status instanceof Expr ? $this->statuses($status) : [Response::HTTP_OK],
        );
    }

    /**
     * The format-agnostic responder is handed a `Result`; only `Result::noContent()` says what the body is.
     *
     * @return list<ResponseShape>
     */
    private function resultResponse(Expr $result, ActionScope $scope): array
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
    private function bareResponse(Expr\New_ $new): array
    {
        $arguments = $new->getArgs();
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
            $this->statuses($status),
        );
    }

    /**
     * @param array<Arg> $arguments
     */
    private static function argument(array $arguments, int $position, string $name): ?Expr
    {
        foreach ($arguments as $index => $argument) {
            if ($argument->name?->toString() === $name || (null === $argument->name && $index === $position)) {
                return $argument->value;
            }
        }

        return null;
    }

    /**
     * @return list<int>
     */
    private function statuses(Expr $expression): array
    {
        if ($expression instanceof Expr\Ternary && $expression->if instanceof Expr) {
            return [...$this->statuses($expression->if), ...$this->statuses($expression->else)];
        }

        if ($expression instanceof Node\Scalar\Int_) {
            return [$expression->value];
        }

        if (
            $expression instanceof Expr\ClassConstFetch
            && $expression->class instanceof Node\Name
            && $expression->name instanceof Node\Identifier
        ) {
            $value = \constant($expression->class->toString() . '::' . $expression->name->toString());

            if (\is_int($value)) {
                return [$value];
            }
        }

        throw new ContractDerivationFailed('the status is not a constant');
    }
}
