<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Shared\Tenancy\Infrastructure\Registry\TenancyRegistry;
use Erpify\Tests\Support\OpenApi\CommittedDocument;
use Erpify\Tests\Support\TenantRoutes;
use Erpify\Tests\Support\TenantRouteSourceMaps;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * What {@see TenantIsolationPolicyGateTest} compares the registry with is read whole: the ids a request may carry, off
 * the OpenAPI document, and the sorts and id filters, off the repositories' source.
 *
 * @internal
 */
#[CoversNothing]
final class TenantIsolationUniverseGateTest extends TestCase
{
    #[Test]
    public function aSortNobodyWalksIsReported(): void
    {
        [$name, $declaration] = TenancyRegistry::parse('banks => tenant-scoped :: collection bank by name :: cursor');
        $registry = [$name => $declaration];

        $this->assertSame([], TenantRouteSourceMaps::sortViolations($registry, [['name']]));
        $this->assertCount(1, TenantRouteSourceMaps::sortViolations($registry, [['name', 'createdAt']]));
        $this->assertCount(1, TenantRouteSourceMaps::sortViolations($registry, [['name'], ['name']]));
    }

    #[Test]
    public function theSortsAreReadOffTheSource(): void
    {
        $this->assertSame(
            [['name', 'createdAt'], ['joinedAt']],
            TenantRouteSourceMaps::sortMapsIn([
                "return new SortFieldMap([\n  'name' => 'b.name', // the stored name\n  'createdAt' => 'b.at',\n]);",
                "return new SortFieldMap(['joinedAt' => 'm.at']);",
                'return 1;',
            ]),
        );
    }

    #[Test]
    public function aFilterByIdNobodyProbesIsReported(): void
    {
        $idFilters = TenantRouteSourceMaps::idFiltersIn([<<<'PHP'
            return new SearchFieldMap([
                // Kept as text.
                'name' => new FieldMapping("CONCAT(b.name, ' ', LOWER(b.code))", operators: [FilterOperator::Eq]),
                'bankId' => new FieldMapping(
                    'b.id',
                    operators: [FilterOperator::Eq],
                    requiresUuidValues: true,
                ),
            ]);
            PHP, 'new SearchFieldMap([]),']);
        [$name, $declaration] = TenancyRegistry::parse('banks => tenant-scoped :: filter bankId=bank');

        $this->assertSame([['bankId'], []], $idFilters);
        $this->assertSame([], TenantRouteSourceMaps::filterViolations([$name => $declaration], $idFilters));
        $this->assertCount(1, TenantRouteSourceMaps::filterViolations([$name => $declaration], []));
        $this->assertCount(1, TenantRouteSourceMaps::filterViolations([], $idFilters));
    }

    #[Test]
    public function aFieldMapThatIsNotALiteralIsRefused(): void
    {
        $this->expectException(RuntimeException::class);

        TenantRouteSourceMaps::idFiltersIn(['return new SearchFieldMap($this->fields());']);
    }

    #[Test]
    public function aSortMapThatIsNotALiteralIsRefused(): void
    {
        $this->expectException(RuntimeException::class);

        TenantRouteSourceMaps::sortMapsIn(['return new SortFieldMap($this->sorts());']);
    }

    /**
     * An id reaches a payload directly, through a reference, inside an object, as an item of a list or behind a
     * nullable union, and each of them names a row.
     */
    #[Test]
    public function anIdIsFoundWhereverThePayloadHoldsIt(): void
    {
        $uuid = ['type' => 'string', 'format' => 'uuid'];
        $document = CommittedDocument::of([
            'paths' => [],
            'components' => ['schemas' => [
                'Command' => ['type' => 'object', 'properties' => [
                    'direct' => $uuid,
                    'referenced' => ['$ref' => '#/components/schemas/Id'],
                    'nested' => ['type' => 'object', 'properties' => ['inner' => $uuid]],
                    'listed' => ['type' => 'array', 'items' => $uuid],
                    'nullable' => ['anyOf' => [$uuid, ['type' => 'null']]],
                    'nullableReference' => ['anyOf' => [
                        ['$ref' => '#/components/schemas/Id'], ['type' => 'null'],
                    ]],
                    'plain' => ['type' => 'string'],
                ]],
                'Id' => $uuid,
            ]],
        ]);

        $route = TenantRoutes::describe('thing', [], $document, ['requestBody' => [
            'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Command']]],
        ], 'parameters' => [
            ['name' => 'afterId', 'in' => 'query', 'schema' => $uuid],
            ['name' => 'limit', 'in' => 'query', 'schema' => ['type' => 'integer']],
            ['name' => 'id', 'in' => 'path', 'schema' => $uuid],
        ]]);

        $this->assertSame(['afterId'], $route->uuidQueryParameters);
        $this->assertSame(
            ['direct', 'referenced', 'nested.inner', 'listed', 'nullable', 'nullableReference'],
            $route->uuidBodyProperties,
        );
    }
}
