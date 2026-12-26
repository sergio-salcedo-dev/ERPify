<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Shared\Search\Application\Http\SearchQuery;
use Erpify\Tests\Fixtures\OpenApi\CreateWidgetCommand;
use Erpify\Tests\Fixtures\OpenApi\WidgetController;
use Erpify\Tests\Fixtures\OpenApi\WidgetPartResource;
use Erpify\Tests\Fixtures\OpenApi\WidgetResource;
use Erpify\Tests\Support\OpenApi\OperationReader;
use Erpify\Tests\Support\OpenApi\OperationShape;
use Erpify\Tests\Support\OpenApi\ResponseKind;
use Erpify\Tests\Support\OpenApi\ResponseShape;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What the reader derives from an action, and — the half that matters more — what it declines to derive.
 *
 * @internal
 */
#[CoversNothing]
final class OpenApiOperationReaderTest extends TestCase
{
    /**
     * @param list<array{int, ResponseKind, list<class-string>}> $expected
     */
    #[Test]
    #[DataProvider('provideAnAnswerGivenThroughASharedResponderIsDerivedCases')]
    public function anAnswerGivenThroughASharedResponderIsDerived(string $action, array $expected): void
    {
        $shape = $this->read($action, 'GET');

        $this->assertSame([], $shape->underivable);
        $this->assertSame($expected, \array_map(
            static fn (ResponseShape $response): array => [$response->status, $response->kind, $response->resources],
            $shape->responses,
        ));
    }

    /**
     * @return iterable<string, array{string, list<array{int, ResponseKind, list<class-string>}>}>
     */
    public static function provideAnAnswerGivenThroughASharedResponderIsDerivedCases(): iterable
    {
        $widget = [WidgetResource::class];

        yield 'a mapper call, default status' => ['show', [[200, ResponseKind::Single, $widget]]];
        yield 'a positional status constant' => ['create', [[201, ResponseKind::Single, $widget]]];
        yield 'a `new` and a named status' => ['createLoosely', [[202, ResponseKind::Single, $widget]]];
        yield 'a ternary of two constants is two answers' => [
            'upsert',
            [[200, ResponseKind::Single, $widget], [201, ResponseKind::Single, $widget]],
        ];
        yield 'a page, typed by the mapper docblock' => ['search', [[200, ResponseKind::Page, $widget]]];
        yield 'a collection kept in a variable for a header' => ['listAll', [[200, ResponseKind::Collection, $widget]]];
        yield 'a collection built by array_map' => ['listMapped', [[200, ResponseKind::Collection, $widget]]];
        yield 'a mapper returning a union' => [
            'either',
            [[200, ResponseKind::Single, [WidgetPartResource::class, WidgetResource::class]]],
        ];
        yield 'a resource with no envelope' => ['bare', [[200, ResponseKind::Bare, $widget]]];
        yield 'Result::noContent()' => ['remove', [[204, ResponseKind::Empty, []]]];
        yield 'a bare Response with a status' => ['accept', [[202, ResponseKind::Empty, []]]];
        yield 'an answer built in a private method the action calls' => ['delegated', [[204, ResponseKind::Empty, []]]];
        yield 'an answer built in a static method of the same class' => [
            'throughAStaticHelper',
            [[410, ResponseKind::Empty, []]],
        ];
        yield 'a status named through self::' => ['ownStatusConstant', [[201, ResponseKind::Single, $widget]]];
    }

    #[Test]
    #[DataProvider('provideAnAnswerBuiltAnyOtherWayIsReportedNotGuessedCases')]
    public function anAnswerBuiltAnyOtherWayIsReportedNotGuessed(string $action, string $reason): void
    {
        $shape = $this->read($action, 'GET');

        $this->assertSame([], $shape->responses);
        $this->assertStringContainsString($reason, $shape->underivable[OperationShape::RESPONSE] ?? '');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideAnAnswerBuiltAnyOtherWayIsReportedNotGuessedCases(): iterable
    {
        yield 'a hand-built JsonResponse' => ['handBuiltJson', 'JsonResponse'];
        yield 'a Result carrying an array literal' => ['handBuiltResult', 'hand-assembled Result'];
        yield 'a Response given content' => ['bytes', 'HttpFoundation\Response, not through a resource DTO'];
        yield 'an expression with no declared type' => ['untypedMapper', 'not a mapper call'];
        yield 'a status that is not a constant' => ['computedStatus', 'the status is not an integer constant'];
        yield 'one status, two bodies' => ['twoBodies', 'two different bodies'];
        yield 'a helper parameter, typed by no assignment of its own' => [
            'throughAParameter',
            '$resource is not assigned exactly once in ok()',
        ];
        yield 'one branch answers some other way' => ['oneBranchUnread', 'not an answer built by a shared responder'];
        yield 'a responder received as an argument' => ['responderAsAnArgument', 'injected, class-typed collaborator'];
        yield 'a response rewritten after it is built' => ['rewrittenAfterwards', '$response is rewritten'];
        yield 'envelope keys beside a collection' => ['collectionWithMeta', 'envelope keys beside the resources'];
        yield 'a body under 204' => ['bodyUnderNoContent', 'a body is answered under 204'];
        yield 'a responder referred to, not called' => ['responderNotCalled', 'not an answer built by a shared'];
        yield 'a helper the class takes from a trait' => ['inheritedHelper', 'inherits or takes from a trait'];
    }

    #[Test]
    public function theRequestHalfIsReadOffTheParameters(): void
    {
        $shape = $this->read('create', 'POST');

        $this->assertSame(CreateWidgetCommand::class, $shape->body);
        $this->assertTrue($shape->strictBody);
        $this->assertArrayNotHasKey(OperationShape::REQUEST, $shape->underivable);
        $this->assertFalse($this->read('createLoosely', 'POST')->strictBody);
        $this->assertSame([SearchQuery::class], $this->read('search', 'GET')->query);
    }

    #[Test]
    public function aPathPlaceholderTakesTheTypeOfTheParameterBoundToIt(): void
    {
        $this->assertSame(
            ['id' => 'string', 'page' => 'integer'],
            (new OperationReader())->read(WidgetController::class, 'show', 'GET', ['id', 'page'])->pathTypes,
        );
    }

    #[Test]
    public function aWriteThatMapsNoPayloadIsNeverAssumedBodiless(): void
    {
        $this->assertArrayHasKey(OperationShape::REQUEST, $this->read('bodilessWrite', 'POST')->underivable);
        $this->assertArrayNotHasKey(OperationShape::REQUEST, $this->read('bodilessWrite', 'DELETE')->underivable);
    }

    private function read(string $action, string $method): OperationShape
    {
        return (new OperationReader())->read(WidgetController::class, $action, $method, []);
    }
}
