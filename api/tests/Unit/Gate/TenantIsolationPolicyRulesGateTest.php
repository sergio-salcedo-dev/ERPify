<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Tests\Support\OpenApi\CommittedDocument;
use Erpify\Tests\Support\TenancyRegistry;
use Erpify\Tests\Support\TenantRoute;
use Erpify\Tests\Support\TenantRouteProbe;
use Erpify\Tests\Support\TenantRouteRules;
use Erpify\Tests\Support\TenantRoutes;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Drives each rule of {@see TenantIsolationPolicyGateTest} over input that breaks it.
 *
 * @internal
 */
#[CoversNothing]
final class TenantIsolationPolicyRulesGateTest extends TestCase
{
    #[DataProvider('provideALineAgreesWithItsRouteOrIsReportedCases')]
    #[Test]
    public function aLineAgreesWithItsRouteOrIsReported(string $line, TenantRoute $route, ?string $complaint): void
    {
        [$name, $declaration] = TenancyRegistry::parse('thing => ' . $line);
        $violations = TenantRouteRules::violations([$name => $declaration], ['thing' => $route]);

        if (null === $complaint) {
            $this->assertSame([], $violations);

            return;
        }

        $this->assertCount(1, $violations, \implode("\n", $violations));
        $this->assertStringContainsString($complaint, $violations[0]);
    }

    /**
     * @return iterable<string, array{string, TenantRoute, string|null}>
     */
    public static function provideALineAgreesWithItsRouteOrIsReportedCases(): iterable
    {
        $bare = new TenantRoute('thing');
        $byId = new TenantRoute('thing', ['id']);
        $byPage = new TenantRoute('thing', ['id', 'page']);
        $pages = new TenantRoute('thing', isPaginated: true);
        $public = new TenantRoute('thing', isPublic: true);
        $naming = new TenantRoute('thing', [], ['bankId', 'alias'], ['bankId']);
        $opaque = new TenantRoute('thing', [], hasUndocumentedBody: true);

        yield 'an id with its probe' => ['tenant-scoped :: path id=bank', $byId, null];
        yield 'the same, owed' => ['tenant-scoped :: path id=bank :: unscoped until mt-3', $byId, null];
        yield 'an id nobody probes' => [
            'tenant-scoped :: method aProbe', $byId, 'path parameter `id` has no clause',
        ];
        yield 'a parameter the route does not have' => [
            'tenant-scoped :: path id=bank', $bare, 'it has no path parameter `id`',
        ];
        yield 'a parameter that names no row' => ['tenant-scoped :: path id=bank :: fixed page=1', $byPage, null];
        yield 'an id passed off as one' => ['tenant-scoped :: fixed id=1', $byId, 'it takes a `path` clause'];
        yield 'a payload id with its probe' => ['tenant-scoped :: body bankId=bank', $naming, null];
        yield 'a payload id nobody probes' => [
            'tenant-scoped :: accepts alias=alias', $naming, 'names a row by `bankId`',
        ];
        yield 'a payload property that does not exist' => [
            'tenant-scoped :: body bankId=bank :: accepts iban=iban', $naming, 'no property `iban`',
        ];
        yield 'any property of an undocumented payload' => ['tenant-scoped :: body bankId=bank', $opaque, null];
        yield 'a list with its walk' => ['tenant-scoped :: collection bank by name', $pages, null];
        yield 'a list nobody walks' => ['tenant-scoped :: method aProbe', $pages, 'owes a `collection` clause'];
        yield 'a walk over no list' => ['tenant-scoped :: collection bank by name', $bare, 'no `collection` to walk'];
        yield 'no probe at all' => ['tenant-scoped', $bare, 'names no probe'];
        yield 'a clause that is none' => ['tenant-scoped :: checked by hand', $bare, 'is not a probe clause'];
        yield 'the caller, by session' => ['identity-scoped', $bare, null];
        yield 'the caller, by id' => ['identity-scoped :: path id=self answers 403', $byId, null];
        yield 'the caller, by an id left out' => ['identity-scoped', $byId, 'path parameter `id` has no clause'];
        yield 'somebody else as the caller' => [
            'identity-scoped :: path id=member', $byId, 'takes only `path <parameter>=self`',
        ];
        yield 'a caller who names a row' => [
            'identity-scoped', $naming, 'its payload names a row by id',
        ];
        yield 'the caller as a tenant' => ['tenant-scoped :: path id=self', $byId, 'is `identity-scoped`'];
        yield 'a public route' => ['anonymous', $public, null];
        yield 'a public route as a private one' => ['identity-scoped', $public, 'its verdict is `anonymous`'];
        yield 'a private route as a public one' => ['anonymous', $bare, 'admits its path'];
        yield 'a public route with a clause' => ['anonymous :: a reason', $public, '`anonymous` takes no clause'];
        yield 'a platform route with its reason' => ['platform :: liveness', $bare, null];
        yield 'a platform route without one' => ['platform', $bare, '`platform` takes one clause'];
        yield 'a platform route owed to a story' => [
            'platform :: liveness :: unscoped until mt-3', $bare, 'only a `tenant-scoped` route can be owed',
        ];
        yield 'a verdict that is none' => ['tenant-scooped :: path id=bank', $bare, 'is not a verdict'];
    }

    #[Test]
    public function aRouteWithoutALineAndALineWithoutARouteAreReported(): void
    {
        [$name, $declaration] = TenancyRegistry::parse('gone => platform :: liveness');

        $this->assertSame(
            ['planted: unclassified.', 'gone: classified, but it does not exist.'],
            TenantRouteRules::violations([$name => $declaration], ['planted' => new TenantRoute('planted')]),
        );
    }

    #[DataProvider('provideAMalformedClauseIsRefusedCases')]
    #[Test]
    public function aMalformedClauseIsRefused(string $clause): void
    {
        $this->expectException(RuntimeException::class);

        TenantRouteProbe::parse($clause);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAMalformedClauseIsRefusedCases(): iterable
    {
        yield 'a resource left out' => ['path id='];
        yield 'a kind left out' => ['id=bank'];
        yield 'a walk without its sorts' => ['collection bank'];
        yield 'an answer that is no refusal' => ['path id=bank answers 200'];
        yield 'an answer nobody reads' => ['accepts name=bankName answers 409'];
        yield 'a tail' => ['path id=bank and more'];
    }

    #[Test]
    public function aProbeIsReadWithEverythingItsClauseSays(): void
    {
        $path = TenantRouteProbe::parse('path id=document answers 409');
        $collection = TenantRouteProbe::parse('collection bank,emptyBank by name,createdAt');

        $this->assertSame([TenantRouteProbe::PATH, 'id', 'document', 409], [
            $path->kind, $path->subject, $path->value, $path->refusal,
        ]);
        $this->assertSame([TenantRouteProbe::COLLECTION, ['bank', 'emptyBank'], ['name', 'createdAt']], [
            $collection->kind, $collection->shows, $collection->sorts,
        ]);
        $this->assertSame(TenantRouteProbe::NOT_FOUND, TenantRouteProbe::parse('path id=bank')->refusal);
        $this->assertSame('aProbe', TenantRouteProbe::parse('method aProbe')->subject);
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
        ]]);

        $this->assertSame(
            ['direct', 'referenced', 'nested.inner', 'listed', 'nullable', 'nullableReference'],
            $route->uuidBodyProperties,
        );
    }

    #[Test]
    public function aSortNobodyWalksIsReported(): void
    {
        [$name, $declaration] = TenancyRegistry::parse('banks => tenant-scoped :: collection bank by name');
        $registry = [$name => $declaration];

        $this->assertSame([], TenantRouteRules::sortViolations($registry, [['name']]));
        $this->assertCount(1, TenantRouteRules::sortViolations($registry, [['name', 'createdAt']]));
        $this->assertCount(1, TenantRouteRules::sortViolations($registry, [['name'], ['name']]));
    }

    #[Test]
    public function theSortsAreReadOffTheSource(): void
    {
        $this->assertSame(
            [['name', 'createdAt'], ['joinedAt']],
            TenantRouteRules::sortMapsIn([
                "return new SortFieldMap([\n  'name' => 'b.name', // the stored name\n  'createdAt' => 'b.at',\n]);",
                "return new SortFieldMap(['joinedAt' => 'm.at']);",
                'return 1;',
            ]),
        );
    }

    #[Test]
    public function aSortMapThatIsNotALiteralIsRefused(): void
    {
        $this->expectException(RuntimeException::class);

        TenantRouteRules::sortMapsIn(['return new SortFieldMap($this->sorts());']);
    }
}
