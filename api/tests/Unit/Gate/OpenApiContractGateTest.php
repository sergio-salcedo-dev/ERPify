<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Tests\Support\AllowlistFile;
use Erpify\Tests\Support\Dig;
use Erpify\Tests\Support\OpenApi\CommittedDocument;
use Erpify\Tests\Support\OpenApi\OpenApiGenerator;
use Erpify\Tests\Support\OpenApi\OperationShape;
use Erpify\Tests\Support\OpenApi\UntypedOperations;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The committed OpenAPI document, held to the two registries beside it.
 *
 * `make php.lint.openapi` proves the document is what the generator produces today. This reads the three
 * committed files against each other, so the claims survive a generator that changes:
 *
 *  - every route of `api/.route-manifest.json` is an operation and every operation is a route, verb for verb —
 *    the manifest is the prod router's inventory, so a document describing a dev-only route, or silent about a
 *    production one, is refused;
 *  - an operation is marked `x-untyped` exactly when `api/.openapi-untyped-operations` registers it, facet for
 *    facet, and an untyped response promises no body;
 *  - the registry's size is pinned, so a line added or removed shows up as an edit to
 *    {@see self::UNTYPED_FACETS} that a reviewer reads — a tripwire, not a ratchet: nothing mechanical stops
 *    the number being raised;
 *  - every operation answers a refusal with the one shared problem document.
 *
 * A green says nothing about whether a schema is true of the code — the functional conformance tests and the
 * freshness gate carry that — nor about what a registered reason claims.
 *
 * @internal
 */
#[CoversNothing]
final class OpenApiContractGateTest extends TestCase
{
    private const string API_ROOT = __DIR__ . '/../../..';

    /**
     * How many facets the registry holds. An equality, not a ratchet: nothing here can tell a number raised for
     * a good reason from one raised to get past the gate. What it buys is that the registry cannot change size
     * without this line changing in the same diff, where a reviewer reads it.
     */
    private const int UNTYPED_FACETS = 18;

    private const int MIN_OPERATIONS = 40;

    #[Test]
    public function theDocumentAndTheRouteManifestListTheSameOperations(): void
    {
        $manifest = \file_get_contents(self::API_ROOT . '/.route-manifest.json');
        $this->assertIsString($manifest, 'api/.route-manifest.json is missing. Run `make sf.routes.manifest`.');
        $routed = [];

        foreach (Dig::array(\json_decode($manifest, true, 512, JSON_THROW_ON_ERROR)) as $name => $route) {
            $methods = Dig::array($route, 'methods');

            $this->assertCount(1, $methods, $name . ' admits several methods; the generator refuses such a route.');
            $routed[$name] = \strtolower(Dig::string($methods, 0)) . ' ' . Dig::string($route, 'path');
        }

        $documented = \array_map(
            static fn (array $entry): string => $entry['verb'] . ' ' . $entry['path'],
            $this->operations(),
        );
        \ksort($routed);
        \ksort($documented);

        $this->assertGreaterThanOrEqual(
            self::MIN_OPERATIONS,
            \count($documented),
            'The document lists implausibly few operations.',
        );
        $this->assertSame($routed, $documented, 'Regenerate both: `make sf.routes.manifest` and `make sf.openapi`.');
    }

    #[Test]
    public function anOperationIsMarkedUntypedExactlyWhenTheRegistrySaysSo(): void
    {
        $registry = UntypedOperations::fromFile(self::API_ROOT . '/.openapi-untyped-operations');
        $registered = [];

        foreach ($registry->routeNames() as $name) {
            $facets = $registry->of($name);
            \ksort($facets);
            $registered[$name] = $facets;
        }

        $marked = \array_filter(\array_map(
            static fn (array $entry): mixed => $entry['operation'][OpenApiGenerator::UNTYPED] ?? [],
            $this->operations(),
        ));
        \ksort($registered);
        \ksort($marked);

        $this->assertSame($registered, $marked);
    }

    #[Test]
    public function theSizeOfTheUntypedRegistryIsADecisionSomebodyReads(): void
    {
        $this->assertCount(
            self::UNTYPED_FACETS,
            AllowlistFile::entries(self::API_ROOT . '/.openapi-untyped-operations'),
            'The untyped registry changed size. Removing a line: lower UNTYPED_FACETS with it. Adding one:'
            . ' state the facet through a DTO instead, or raise the number in the same commit as the reason.',
        );
    }

    #[Test]
    public function everyOperationStatesItsSuccessAndAnswersARefusalWithTheSharedProblem(): void
    {
        foreach ($this->operations() as $name => $entry) {
            $responses = Dig::array($entry['operation'], 'responses');
            $untyped = $entry['operation'][OpenApiGenerator::UNTYPED] ?? [];
            $untypedResponse = \is_array($untyped) && isset($untyped[OperationShape::RESPONSE]);

            $this->assertSame(['$ref' => '#/components/responses/Problem'], $responses['default'] ?? null, $name);
            $this->assertSame(
                $untypedResponse,
                isset($responses['2XX']),
                $name . ': `2XX` is the untyped marker and nothing else.',
            );
            $this->assertGreaterThanOrEqual(2, \count($responses), $name . ' states no success answer.');

            if ($untypedResponse) {
                $this->assertArrayNotHasKey(
                    'content',
                    Dig::array($responses, '2XX'),
                    $name . ' is untyped and must promise no body.',
                );
            }
        }
    }

    /**
     * @return array<string, array{verb: string, path: string, operation: array<array-key, mixed>}> by operation id
     */
    private function operations(): array
    {
        return CommittedDocument::atApiRoot(self::API_ROOT)->operations();
    }
}
