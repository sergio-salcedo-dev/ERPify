<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Tests\Support\TenancyRegistry;
use Erpify\Tests\Support\TenancyTableFacts;
use Erpify\Tests\Support\TenancyTableRules;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Drives each rule of {@see \Erpify\Tests\Functional\Gate\TenancyTablePolicyGateTest} over facts that break it,
 * with no database: a rule only ever seen green over a healthy schema has not been shown able to fail.
 *
 * @internal
 */
#[CoversNothing]
final class TenancyTableRulesGateTest extends TestCase
{
    private const array SCOPED = ['organization_id' => ['type' => 'uuid', 'nullable' => false]];

    #[DataProvider('provideALineAgreesWithTheSchemaOrIsReportedCases')]
    #[Test]
    public function aLineAgreesWithTheSchemaOrIsReported(
        string $line,
        TenancyTableFacts $facts,
        ?string $complaint,
    ): void {
        [$table, $declaration] = TenancyRegistry::parse('thing => ' . $line);
        $violations = TenancyTableRules::violations([$table => $declaration], ['thing' => $facts]);

        if (null === $complaint) {
            $this->assertSame([], $violations);

            return;
        }

        $this->assertCount(1, $violations);
        $this->assertStringContainsString($complaint, $violations[0]);
    }

    /**
     * @return iterable<string, array{string, TenancyTableFacts, string|null}>
     */
    public static function provideALineAgreesWithTheSchemaOrIsReportedCases(): iterable
    {
        $scoped = new TenancyTableFacts(self::SCOPED, true, true, [], true);
        $bare = new TenancyTableFacts([], false, false, [], null);
        $global = new TenancyTableFacts(self::SCOPED, true, true, ['uniq_name'], true);
        $log = new TenancyTableFacts(['tenant_id' => ['type' => 'uuid', 'nullable' => true]], false, false, [], null);

        yield 'a scoped table' => ['tenant-owned', $scoped, null];
        yield 'a scoped raw-DBAL table' => [
            'tenant-owned', new TenancyTableFacts(self::SCOPED, true, true, [], null), null,
        ];
        yield 'an unscoped table that is owed' => ['tenant-owned :: unscoped until mt-3', $bare, null];
        yield 'a declared global unique' => ['tenant-owned :: global-unique uniq_name: a reason', $global, null];
        yield 'an identity table' => ['identity', $bare, null];
        yield 'a log with its column' => ['shared-log :: tenant_id nullable', $log, null];
        yield 'a log with a note' => ['shared-log :: keyed by event', $bare, null];
        yield 'a platform table' => ['platform :: a reason', $bare, null];

        yield 'no column' => [
            'tenant-owned', new TenancyTableFacts([], true, true, [], true), 'no `organization_id uuid NOT NULL`',
        ];
        yield 'a nullable column' => [
            'tenant-owned',
            new TenancyTableFacts(['organization_id' => ['type' => 'uuid', 'nullable' => true]], true, true, [], true),
            'no `organization_id uuid NOT NULL`',
        ];
        yield 'a text column' => [
            'tenant-owned',
            new TenancyTableFacts(['organization_id' => ['type' => 'text', 'nullable' => false]], true, true, [], true),
            'no `organization_id uuid NOT NULL`',
        ];
        yield 'no foreign key' => [
            'tenant-owned', new TenancyTableFacts(self::SCOPED, false, true, [], true), 'no foreign key',
        ];
        yield 'no index' => [
            'tenant-owned', new TenancyTableFacts(self::SCOPED, true, false, [], true), 'no index led',
        ];
        yield 'an undeclared global unique' => ['tenant-owned', $global, '`uniq_name` omits the organization'];
        yield 'a mutable entity' => [
            'tenant-owned', new TenancyTableFacts(self::SCOPED, true, true, [], false), 'no readonly',
        ];
        yield 'a suffix on a scoped table' => ['tenant-owned :: unscoped until mt-3', $scoped, 'suffix is stale'];
        yield 'a clause for an index that is gone' => [
            'tenant-owned :: global-unique uniq_name: a reason', $scoped, 'drop the clause',
        ];
        yield 'a global unique without a reason' => [
            'tenant-owned :: global-unique uniq_name :: unscoped until mt-3', $bare, 'unknown clause',
        ];
        yield 'an unknown clause' => ['tenant-owned :: a note', $scoped, 'unknown clause'];
        yield 'a log with no explanation' => ['shared-log', $log, 'states how'];
        yield 'a log without its column' => ['shared-log :: tenant_id nullable', $bare, 'no nullable uuid column'];
        yield 'a column clause with a note in it' => [
            'shared-log :: tenant_id nullable, for now', $log, 'says more than its column',
        ];
        yield 'platform without a reason' => ['platform', $bare, 'needs its reason'];
        yield 'an unknown verdict' => ['global', $bare, 'unknown verdict'];
    }

    #[Test]
    public function anUnclassifiedTableAndAStaleLineAreReported(): void
    {
        [$table, $declaration] = TenancyRegistry::parse('gone => identity');

        $this->assertSame(
            ['new: unclassified.', 'gone: classified, but it does not exist.'],
            TenancyTableRules::violations(
                [$table => $declaration],
                ['new' => new TenancyTableFacts([], false, false, [], null)],
            ),
        );
    }
}
