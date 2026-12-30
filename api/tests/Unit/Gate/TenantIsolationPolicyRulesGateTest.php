<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Shared\Tenancy\Infrastructure\Registry\TenancyRegistry;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\Gate\TenantIsolation\RowDifference;
use Erpify\Tests\Functional\Gate\TenantIsolation\SeededOrganization;
use Erpify\Tests\Support\TenantRoute;
use Erpify\Tests\Support\TenantRouteProbe;
use Erpify\Tests\Support\TenantRouteRules;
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
    /**
     * @param list<string> $filed the tables where the request filed a row of nobody
     */
    #[DataProvider('provideARequestThatOwesARowOfNobodyFilesExactlyOneCases')]
    #[Test]
    public function aRequestThatOwesARowOfNobodyFilesExactlyOne(array $filed, int $complaints): void
    {
        $caller = new SeededOrganization(FixedTenantContext::ORGANIZATION_ID, 'administrator', [], 1);
        $after = \array_map(
            static fn (string $table, int $row): string => $table . \sprintf(
                ' {"id": %d, "organization_id": null}',
                $row,
            ),
            $filed,
            \array_keys($filed),
        );

        $said = \iterator_to_array((new RowDifference([], $after))->misfiledBy($caller, 'image'), false);

        $this->assertCount($complaints, $said, \implode("\n", $said));
    }

    /**
     * @return iterable<string, array{list<string>, int}>
     */
    public static function provideARequestThatOwesARowOfNobodyFilesExactlyOneCases(): iterable
    {
        yield 'one' => [['image'], 0];
        yield 'none' => [[], 1];
        yield 'two' => [['image', 'image'], 1];
        yield 'one there and one elsewhere' => [['image', 'bank'], 1];
    }

    #[DataProvider('provideALineAgreesWithItsRouteOrIsReportedCases')]
    #[DataProvider('provideALineOfAnotherVerdictAgreesOrIsReportedCases')]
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
        $naming = new TenantRoute('thing', [], ['bankId', 'alias'], ['bankId']);
        $after = new TenantRoute('thing', uuidQueryParameters: ['afterId']);
        $opaque = new TenantRoute('thing', [], hasUndocumentedBody: true);

        yield 'an id with its probe' => ['tenant-scoped :: path id=bank', $byId, null];
        yield 'the same, owed' => ['tenant-scoped :: path id=bank until mt-3', $byId, null];
        yield 'a whole line owed' => [
            'tenant-scoped :: path id=bank :: unscoped until mt-3', $byId, 'never the whole line',
        ];
        yield 'an id in several states' => ['tenant-scoped :: path id=emptyBank,bank', $byId, null];
        yield 'an id with two clauses' => [
            'tenant-scoped :: path id=emptyBank :: path id=bank', $byId, '2 clauses over `path id`',
        ];
        yield 'an id probed and fixed' => [
            'tenant-scoped :: path page=bank :: fixed page=1 :: path id=bank', $byPage, '2 clauses over `path page`',
        ];
        yield 'an id in the query' => ['tenant-scoped :: query afterId=bank answers 200', $after, null];
        yield 'an id in the query nobody probes' => [
            'tenant-scoped :: method aProbe', $after, 'its `afterId` names a row',
        ];
        yield 'an id the query does not have' => [
            'tenant-scoped :: query afterId=bank', $bare, 'no id called `afterId`',
        ];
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
        yield 'a list with its walk' => [
            'tenant-scoped :: collection bank by name until mt-3 :: count until mt-3 :: cursor', $pages, null,
        ];
        yield 'a list that states no count' => ['tenant-scoped :: collection bank by name :: cursor', $pages, null];
        yield 'a list whose cursor nobody tries' => [
            'tenant-scoped :: collection bank by name :: count', $pages, 'owes `collection`',
        ];
        yield 'a cursor away from its walk' => [
            'tenant-scoped :: collection bank by name :: method aProbe :: cursor', $pages, 'in that order',
        ];
        yield 'a filter over no list' => ['tenant-scoped :: filter id=bank', $bare, 'no `collection` to walk'];
        yield 'a list nobody walks' => ['tenant-scoped :: method aProbe', $pages, 'owes `collection`'];
        yield 'a walk over no list' => ['tenant-scoped :: collection bank by name', $bare, 'no `collection` to walk'];
        yield 'no probe at all' => ['tenant-scoped', $bare, 'names no probe'];
        yield 'a clause that is none' => ['tenant-scoped :: checked by hand', $bare, 'is not a probe clause'];
    }

    /**
     * @return iterable<string, array{string, TenantRoute, string|null}>
     */
    public static function provideALineOfAnotherVerdictAgreesOrIsReportedCases(): iterable
    {
        $bare = new TenantRoute('thing');
        $byId = new TenantRoute('thing', ['id']);
        $public = new TenantRoute('thing', isPublic: true);
        $naming = new TenantRoute('thing', [], ['bankId', 'alias'], ['bankId']);

        yield 'the caller, by session' => ['identity-scoped', $bare, null];
        yield 'the caller, whose row nobody owns' => [
            'identity-scoped :: path id=self answers 403 files image of nobody',
            $byId,
            null,
        ];
        yield 'the caller, by id' => ['identity-scoped :: path id=self answers 403', $byId, null];
        yield 'the caller, by an id left out' => ['identity-scoped', $byId, 'path parameter `id` has no clause'];
        yield 'somebody else as the caller' => [
            'identity-scoped :: path id=member', $byId, 'takes only `path <parameter>=self`',
        ];
        yield 'a caller who names a row' => [
            'identity-scoped', $naming, 'names a row by `bankId`, which no `body` clause probes',
        ];
        yield 'a caller who names a row of theirs' => ['identity-scoped :: body bankId=bank', $naming, null];
        yield 'a caller who names a row in the query' => [
            'identity-scoped', new TenantRoute('thing', uuidQueryParameters: ['bankId']), 'its query names a row by id',
        ];
        yield 'a caller owed to a story' => [
            'identity-scoped :: path id=self until mt-8', $byId, 'only a `tenant-scoped` route can be owed',
        ];
        yield 'the caller as a tenant' => ['tenant-scoped :: path id=self', $byId, 'is `identity-scoped`'];
        yield 'a public route' => ['anonymous', $public, null];
        yield 'a public route as a private one' => ['identity-scoped', $public, 'its verdict is `anonymous`'];
        yield 'a private route as a public one' => ['anonymous', $bare, 'admits its path'];
        yield 'a public route with a clause' => ['anonymous :: a reason', $public, '`anonymous` takes no clause'];
        yield 'a platform route with its reason' => ['platform :: liveness', $bare, null];
        yield 'a platform route without one' => ['platform', $bare, '`platform` takes one clause'];
        yield 'a platform route owed to a story' => [
            'platform :: liveness :: unscoped until mt-3', $bare, 'never the whole line',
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
        yield 'a row of nobody outside a path' => ['accepts name=bankName files image of nobody'];
        yield 'an answer nobody reads' => ['accepts name=bankName answers 409'];
        yield 'a walk that declares an answer' => ['filter id=bank answers 200'];
        yield 'two values where one is sent' => ['accepts name=bankName,emptyBankName'];
        yield 'a debt to nothing' => ['path id=bank until later'];
        yield 'a tail' => ['path id=bank and more'];
    }

    #[Test]
    public function aProbeIsReadWithEverythingItsClauseSays(): void
    {
        $path = TenantRouteProbe::parse('path id=document,failedDocument answers 409 until mt-6');
        $collection = TenantRouteProbe::parse('collection bank,emptyBank by name,createdAt');

        $this->assertSame([TenantRouteProbe::PATH, 'id', 'document', ['document', 'failedDocument'], 409, 'mt-6'], [
            $path->kind, $path->subject, $path->resource(), $path->resources, $path->refusal, $path->owedTo,
        ]);
        $this->assertFalse($collection->isOwed());
        $this->assertSame([TenantRouteProbe::COLLECTION, ['bank', 'emptyBank'], ['name', 'createdAt']], [
            $collection->kind, $collection->resources, $collection->sorts,
        ]);
        $this->assertSame(TenantRouteProbe::NOT_FOUND, TenantRouteProbe::parse('path id=bank')->refusal);
        $this->assertSame('aProbe', TenantRouteProbe::parse('method aProbe')->subject);
    }

    #[Test]
    public function aClauseOwedToNoStoryIsReported(): void
    {
        [$name, $declaration] = TenancyRegistry::parse('thing => tenant-scoped :: path id=bank until mt-3');

        $this->assertSame([], TenantRouteRules::owedToNobody([$name => $declaration], ['mt-3']));
        $this->assertCount(1, TenantRouteRules::owedToNobody([$name => $declaration], ['mt-4']));
    }
}
