<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Shared\Tenancy\Infrastructure\Registry\TenancyRegistry;
use Erpify\Tests\Support\TenancyRegistryRules;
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
    #[DataProvider('providePolicyCases')]
    #[DataProvider('provideScopedLogCases')]
    #[DataProvider('provideUnheldCases')]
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
        $scoped = new TenancyTableFacts(self::SCOPED, true, true, [], true, true, false);
        $bare = new TenancyTableFacts([], false, false, [], null, false, false);
        $global = new TenancyTableFacts(self::SCOPED, true, true, ['uniq_name'], true, true, false);

        yield 'a scoped table' => ['tenant-owned', $scoped, null];
        yield 'a scoped raw-DBAL table' => [
            'tenant-owned', new TenancyTableFacts(self::SCOPED, true, true, [], null, true, false), null,
        ];
        yield 'a declared global unique' => ['tenant-owned :: global-unique uniq_name: a reason', $global, null];
        yield 'an identity table' => ['identity', $bare, null];
        yield 'a log with a column that is not the organization' => [
            'shared-log :: scope_id nullable', self::holding('scope_id', 'uuid', nullable: true, scoped: false), null,
        ];
        yield 'a log with a note' => ['shared-log :: keyed by event', $bare, null];
        yield 'a platform table' => ['platform :: a reason', $bare, null];

        yield 'no column' => [
            'tenant-owned',
            new TenancyTableFacts([], true, true, [], true, true, false),
            'no `organization_id uuid NOT NULL`',
        ];
        yield 'a nullable column' => [
            'tenant-owned',
            self::holding('organization_id', 'uuid', nullable: true, scoped: true),
            'no `organization_id uuid NOT NULL`',
        ];
        yield 'a text column' => [
            'tenant-owned',
            self::holding('organization_id', 'text', nullable: false, scoped: true),
            'no `organization_id uuid NOT NULL`',
        ];
        yield 'no foreign key' => [
            'tenant-owned', new TenancyTableFacts(self::SCOPED, false, true, [], true, true, false), 'no foreign key',
        ];
        yield 'no index' => [
            'tenant-owned', new TenancyTableFacts(self::SCOPED, true, false, [], true, true, false), 'no index led',
        ];
        yield 'an undeclared global unique' => ['tenant-owned', $global, '`uniq_name` omits the organization'];
        yield 'a mutable entity' => [
            'tenant-owned', new TenancyTableFacts(self::SCOPED, true, true, [], false, true, false), 'no readonly',
        ];
        yield 'a clause for an index that is gone' => [
            'tenant-owned :: global-unique uniq_name: a reason', $scoped, 'drop the clause',
        ];
        yield 'a global unique without a reason' => [
            'tenant-owned :: global-unique uniq_name', $scoped, 'unknown clause',
        ];
        yield 'an unknown clause' => ['tenant-owned :: a note', $scoped, 'unknown clause'];
        yield 'a log with no explanation' => ['shared-log', $bare, 'states how'];
        yield 'a log without its column' => ['shared-log :: scope_id nullable', $bare, 'no nullable uuid column'];
        yield 'a column clause with a note in it' => [
            'shared-log :: scope_id nullable, for now',
            self::holding('scope_id', 'uuid', nullable: true, scoped: false),
            'says more than its column',
        ];
        yield 'platform without a reason' => ['platform', $bare, 'needs its reason'];
        yield 'an unknown verdict' => ['global', $bare, 'unknown verdict'];
    }

    /**
     * @return iterable<string, array{string, TenancyTableFacts, string|null}>
     */
    public static function provideUnheldCases(): iterable
    {
        $bare = new TenancyTableFacts([], false, false, [], null, false, false);
        $log = self::holding('tenant_id', 'uuid', nullable: true, scoped: false);
        $column = self::holding('organization_id', 'uuid', nullable: true, scoped: false);

        yield 'a column nothing holds, with its reason' => [
            'identity :: organization_id without a policy: a queue', $column, null,
        ];
        yield 'an identity table whose column nothing holds' => ['identity', $column, 'nothing holds'];
        yield 'a platform table whose column nothing holds' => ['platform :: a reason', $column, 'nothing holds'];
        yield 'a log whose column is not said' => ['shared-log :: keyed by event', $log, 'nothing holds'];
        yield 'a reason for one column of two' => [
            'platform :: tenant_id without a policy: a queue',
            new TenancyTableFacts(
                [...$column->columns, ...$log->columns],
                false,
                false,
                [],
                null,
                false,
                false,
            ),
            'nothing holds its `organization_id`',
        ];
        yield 'a reason for a column that is not there' => [
            'platform :: organization_id without a policy: a queue', $bare, 'drop the clause',
        ];
    }

    /**
     * @return iterable<string, array{string, TenancyTableFacts, string|null}>
     */
    public static function providePolicyCases(): iterable
    {
        $scoped = new TenancyTableFacts(self::SCOPED, true, true, [], true, true, false);
        $open = new TenancyTableFacts(self::SCOPED, true, true, [], true, false, false);

        $armed = new TenancyTableFacts(self::SCOPED, true, true, [], true, true, false, ['id', 'user_id']);

        yield 'a declared read arm' => ['tenant-owned :: read by proven key id, user_id: a reason', $armed, null];
        yield 'an undeclared read arm' => ['tenant-owned', $armed, 'by [], and its policies say [id, user_id]'];
        yield 'a read arm wider than its clause' => [
            'tenant-owned :: read by proven key user_id: a reason', $armed, 'by [user_id], and its policies say',
        ];
        yield 'a read arm that is gone' => [
            'tenant-owned :: read by proven key id: a reason', $scoped, 'by [id], and its policies say []',
        ];
        yield 'a read arm without a reason' => ['tenant-owned :: read by proven key id', $scoped, 'unknown clause'];

        $declared = 'tenant-owned :: with rows of nobody, shown by proven key id: a reason';
        $nullable = ['organization_id' => ['type' => 'uuid', 'nullable' => true]];
        $unowned = new TenancyTableFacts($nullable, true, true, [], true, false, false, [], 'id');

        yield 'declared rows of nobody' => [$declared, $unowned, null];
        yield 'rows of nobody shown by another column' => [
            \str_replace('key id', 'key user_id', $declared), $unowned, 'by [user_id], and its policies say [id]',
        ];
        yield 'rows of nobody in a column that takes none' => [
            $declared,
            new TenancyTableFacts(self::SCOPED, true, true, [], true, false, false, [], 'id'),
            'no `organization_id uuid` that may be null',
        ];
        yield 'rows of nobody without a reason' => [
            'tenant-owned :: with rows of nobody, shown by proven key id', $scoped, 'unknown clause',
        ];
        yield 'no policy' => [
            'tenant-owned',
            $open,
            'no forced row-level security policy',
        ];
    }

    /**
     * @return iterable<string, array{string, TenancyTableFacts, string|null}>
     */
    public static function provideScopedLogCases(): iterable
    {
        $column = ['organization_id' => ['type' => 'uuid', 'nullable' => true]];
        $line = 'shared-log :: organization_id nullable :: held by policy';

        yield 'a log of rows of organizations and of nobody' => [
            $line, new TenancyTableFacts($column, true, true, [], null, false, true), null,
        ];
        yield 'one that names the column otherwise' => [
            'shared-log :: tenant_id nullable :: held by policy',
            new TenancyTableFacts(['tenant_id' => $column['organization_id']], true, true, [], null, false, true),
            null,
        ];
        yield 'that one without its index' => [
            'shared-log :: tenant_id nullable :: held by policy',
            new TenancyTableFacts(['tenant_id' => $column['organization_id']], true, false, [], null, false, true),
            'no index led by `tenant_id`',
        ];
        yield 'without its foreign key' => [
            $line, new TenancyTableFacts($column, false, true, [], null, false, true), 'no foreign key',
        ];
        yield 'without its index' => [
            $line, new TenancyTableFacts($column, true, false, [], null, false, true), 'no index led',
        ];
        yield 'without its policy' => [
            $line, new TenancyTableFacts($column, true, true, [], null, false, false), 'admits rows of nobody',
        ];
        yield 'with the policy of a table that has no row of nobody' => [
            $line, new TenancyTableFacts($column, true, true, [], null, true, false), 'admits rows of nobody',
        ];
        yield 'a policy the line does not promise' => [
            'shared-log :: organization_id nullable',
            new TenancyTableFacts($column, true, true, [], null, false, true),
            'it says `held by policy`',
        ];
        yield 'a column that may not be null' => [
            $line,
            new TenancyTableFacts(self::SCOPED, true, true, [], null, false, true),
            'no nullable uuid column `organization_id`',
        ];
        yield 'a tenant table with the policy of a log' => [
            'tenant-owned', new TenancyTableFacts(self::SCOPED, true, true, [], true, false, true),
            'no forced row-level security policy on the organization',
        ];
    }

    /** The two facts such a table has, each said while the line says neither. */
    #[Test]
    public function rowsOfNobodyThatNoLineDeclaresAreReported(): void
    {
        [$table, $declaration] = TenancyRegistry::parse('thing => tenant-owned');
        $column = ['organization_id' => ['type' => 'uuid', 'nullable' => true]];
        $facts = new TenancyTableFacts($column, true, true, [], true, false, false, [], 'id');

        $this->assertSame(
            [
                'thing: the line says a proven key shows its rows of nobody by [], and its policies say [id].',
                'thing: no `organization_id uuid NOT NULL`.',
            ],
            TenancyTableRules::violations([$table => $declaration], ['thing' => $facts]),
        );
    }

    #[Test]
    public function anUnclassifiedTableAndAStaleLineAreReported(): void
    {
        [$table, $declaration] = TenancyRegistry::parse('gone => identity');

        $this->assertSame(
            ['new: ' . TenancyRegistryRules::UNCLASSIFIED, 'gone: classified, but it does not exist.'],
            TenancyTableRules::violations(
                [$table => $declaration],
                ['new' => new TenancyTableFacts([], false, false, [], null, false, false)],
            ),
        );
    }

    /** A table of one column, with everything else a tenant's table needs or with nothing. */
    private static function holding(string $column, string $type, bool $nullable, bool $scoped): TenancyTableFacts
    {
        return new TenancyTableFacts(
            [$column => ['type' => $type, 'nullable' => $nullable]],
            $scoped,
            $scoped,
            [],
            $scoped ? true : null,
            $scoped,
            false,
        );
    }
}
