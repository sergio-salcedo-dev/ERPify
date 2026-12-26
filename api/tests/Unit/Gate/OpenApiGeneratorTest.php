<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Tests\Fixtures\OpenApi\WidgetController;
use Erpify\Tests\Support\Dig;
use Erpify\Tests\Support\OpenApi\ContractDerivationFailed;
use Erpify\Tests\Support\OpenApi\OpenApiGenerator;
use Erpify\Tests\Support\OpenApi\RoutedAction;
use Erpify\Tests\Support\OpenApi\RouterDump;
use Erpify\Tests\Support\OpenApi\UntypedOperations;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The refusals of the document generator and of the two inputs it reads, over fixture actions.
 *
 * `make php.lint.openapi` is green only while the generator agrees to write a document, so what it refuses
 * is half of that gate: an underivable facet nobody registered, a registry line that answers for nothing, a
 * route that is not one path and one verb. Each is provoked here, because on the real tree none of them
 * happens until somebody makes the mistake.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") one test per refusal and per answer shape
 */
#[CoversNothing]
final class OpenApiGeneratorTest extends TestCase
{
    #[Test]
    public function aDerivableActionBecomesOneOperationNamedAfterItsRoute(): void
    {
        $document = (new OpenApiGenerator())->generate(
            [new RoutedAction('widget_show', '/widgets/{id}/{page}', 'GET', WidgetController::class, 'show')],
            UntypedOperations::none(),
        );

        $operation = Dig::array($document, 'paths', '/widgets/{id}/{page}', 'get');

        $this->assertSame('widget_show', Dig::value($operation, 'operationId'));
        $this->assertSame(
            [
                ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']],
                ['name' => 'page', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
            ],
            Dig::value($operation, 'parameters'),
        );
        $this->assertSame(
            ['200', 'default'],
            \array_map(\strval(...), \array_keys(Dig::array($operation, 'responses'))),
        );
        $this->assertSame(
            ['$ref' => '#/components/schemas/WidgetResource'],
            Dig::value(
                $operation,
                'responses',
                '200',
                'content',
                'application/json',
                'schema',
                'properties',
                'data',
            ),
        );
        $this->assertArrayNotHasKey(OpenApiGenerator::UNTYPED, $operation);
        $this->assertArrayHasKey('WidgetResource', Dig::array($document, 'components', 'schemas'));
        $this->assertArrayHasKey('ProblemDetails', Dig::array($document, 'components', 'schemas'));
    }

    #[Test]
    public function aBareAnswerIsTheResourceItselfWithNoEnvelopeAroundIt(): void
    {
        $document = (new OpenApiGenerator())->generate(
            [new RoutedAction('widget_bare', '/widgets/bare', 'GET', WidgetController::class, 'bare')],
            UntypedOperations::none(),
        );

        $this->assertSame(
            ['$ref' => '#/components/schemas/WidgetResource'],
            Dig::value(
                $document,
                'paths',
                '/widgets/bare',
                'get',
                'responses',
                '200',
                'content',
                'application/json',
                'schema',
            ),
        );
    }

    #[Test]
    public function aRegisteredUnderivableFacetIsListedWithItsReasonAndPromisesNoBody(): void
    {
        $document = (new OpenApiGenerator())->generate(
            [new RoutedAction('widget_json', '/widgets/json', 'GET', WidgetController::class, 'handBuiltJson')],
            UntypedOperations::fromLines(['widget_json :: response :: a bare total']),
        );

        $operation = Dig::array($document, 'paths', '/widgets/json', 'get');

        $this->assertSame(['response' => 'a bare total'], Dig::value($operation, OpenApiGenerator::UNTYPED));
        $this->assertSame(['description' => 'Not typed: a bare total'], Dig::value($operation, 'responses', '2XX'));
    }

    /**
     * @param list<string> $registry
     */
    #[Test]
    #[DataProvider('provideTheGeneratorStopsWhenTheCodeAndTheRegistryDisagreeCases')]
    public function theGeneratorStopsWhenTheCodeAndTheRegistryDisagree(
        string $action,
        string $method,
        array $registry,
        string $complaint,
    ): void {
        $this->expectException(ContractDerivationFailed::class);
        $this->expectExceptionMessageIsOrContains($complaint);

        (new OpenApiGenerator())->generate(
            [new RoutedAction('widget_route', '/widgets', $method, WidgetController::class, $action)],
            UntypedOperations::fromLines($registry),
        );
    }

    /**
     * @return iterable<string, array{string, string, list<string>, string}>
     */
    public static function provideTheGeneratorStopsWhenTheCodeAndTheRegistryDisagreeCases(): iterable
    {
        yield 'an underivable response nobody registered' => [
            'handBuiltJson',
            'GET',
            [],
            'register `widget_route :: response :: <reason>`',
        ];
        yield 'a write that maps no payload and nobody registered' => [
            'bodilessWrite',
            'POST',
            [],
            'register `widget_route :: request :: <reason>`',
        ];
        yield 'a line for a facet that is derivable' => [
            'show',
            'GET',
            ['widget_route :: response :: not needed'],
            'the response is registered as untyped but is derivable now',
        ];
        yield 'a line for a route the router does not declare' => [
            'show',
            'GET',
            ['widget_gone :: response :: left behind'],
            'widget_gone: registered as untyped, but the router declares no such route',
        ];
    }

    #[Test]
    #[DataProvider('provideARouterDumpThatIsNotOnePathOneVerbOneActionIsRefusedCases')]
    public function aRouterDumpThatIsNotOnePathOneVerbOneActionIsRefused(string $json, string $complaint): void
    {
        $this->expectException(ContractDerivationFailed::class);
        $this->expectExceptionMessageIsOrContains($complaint);

        RouterDump::actions($json);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideARouterDumpThatIsNotOnePathOneVerbOneActionIsRefusedCases(): iterable
    {
        $route = static fn (array $overrides): string => \json_encode(
            ['widget_show' => $overrides + [
                'path' => '/widgets',
                'method' => 'GET',
                'defaults' => ['_controller' => WidgetController::class . '::show'],
            ]],
            JSON_THROW_ON_ERROR,
        );

        yield 'not JSON' => ['<html>', 'the router dump is not JSON'];
        yield 'no route' => ['{}', 'declares no routes'];
        yield 'any method' => [$route(['method' => 'ANY']), 'admits any method'];
        yield 'several methods' => [$route(['method' => 'GET|POST']), 'admits several methods (GET|POST)'];
        yield 'no controller' => [$route(['defaults' => []]), 'missing its path, method or controller'];
        yield 'an action that does not exist' => [
            $route(['defaults' => ['_controller' => WidgetController::class . '::nowhere']]),
            'is not a loadable action',
        ];
    }

    #[Test]
    public function aRouterDumpIsReadIntoActionsSortedByRouteName(): void
    {
        $json = \json_encode(
            [
                'widget_show' => [
                    'path' => '/widgets/{id}',
                    'method' => 'GET',
                    'defaults' => ['_controller' => WidgetController::class . '::show'],
                ],
                'widget_accept' => [
                    'path' => '/widgets',
                    'method' => 'POST',
                    'defaults' => ['_controller' => WidgetController::class . '::accept'],
                ],
            ],
            JSON_THROW_ON_ERROR,
        );

        $actions = RouterDump::actions($json);

        $this->assertSame(['widget_accept', 'widget_show'], \array_column($actions, 'name'));
        $this->assertSame(['POST', 'GET'], \array_column($actions, 'method'));
        $this->assertSame(['id'], \array_last($actions)?->pathParameters());
    }

    /**
     * @param list<string> $lines
     */
    #[Test]
    #[DataProvider('provideARegistryLineThatIsNotRouteFacetReasonIsRefusedCases')]
    public function aRegistryLineThatIsNotRouteFacetReasonIsRefused(array $lines, string $complaint): void
    {
        $this->expectException(ContractDerivationFailed::class);
        $this->expectExceptionMessageIsOrContains($complaint);

        UntypedOperations::fromLines($lines);
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function provideARegistryLineThatIsNotRouteFacetReasonIsRefusedCases(): iterable
    {
        yield 'no reason' => [['widget_show :: response'], 'is not `<route-name> :: <request|response> :: <reason>`'];
        yield 'an empty reason' => [['widget_show :: response ::'], 'is not `<route-name>'];
        yield 'an unknown facet' => [['widget_show :: headers :: none'], 'is not `<route-name>'];
        yield 'one facet twice' => [
            ['widget_show :: response :: one', 'widget_show :: response :: two'],
            '"widget_show :: response" is registered twice',
        ];
    }

    #[Test]
    public function aRegistryAnswersPerRouteAndPerFacet(): void
    {
        $untyped = UntypedOperations::fromLines([
            'widget_show :: response :: bytes',
            'widget_show :: request :: raw',
            'widget_other :: request :: none read',
        ]);

        $this->assertSame(['response' => 'bytes', 'request' => 'raw'], $untyped->of('widget_show'));
        $this->assertSame([], $untyped->of('widget_absent'));
        $this->assertSame(['widget_show', 'widget_other'], $untyped->routeNames());
    }
}
