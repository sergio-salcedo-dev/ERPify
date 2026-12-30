<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

use Erpify\Shared\Tenancy\Infrastructure\Registry\TenancyDeclaration;
use Erpify\Shared\Tenancy\Infrastructure\Registry\TenancyPolicyClauses;

/**
 * The rules of `api/.tenancy-table-policy` over facts handed in, so each direction can be driven red without a
 * database or a dirty line in the committed registry.
 *
 * @internal test support
 */
final class TenancyTableRules
{
    public const string TENANT_OWNED = 'tenant-owned';

    public const string IDENTITY = 'identity';

    public const string SHARED_LOG = 'shared-log';

    public const string PLATFORM = 'platform';

    private const string COLUMN = 'organization_id';

    /** What a log may call the column that holds the organization of a row. */
    private const string SCOPED_LOG = '/^(organization_id|tenant_id) nullable$/';

    /** The clause of a log whose policy admits rows of nobody. */
    private const string LOG_POLICY = 'held by policy';

    private const string GLOBAL_UNIQUE = 'global-unique ';

    /**
     * @param array<string, TenancyDeclaration> $declarations
     * @param array<string, TenancyTableFacts>  $tables
     *
     * @return list<string>
     */
    public static function violations(array $declarations, array $tables): array
    {
        $violations = TenancyRegistryRules::mismatches($declarations, \array_keys($tables));

        foreach ($tables as $table => $facts) {
            $declaration = $declarations[$table] ?? null;

            if (null === $declaration) {
                continue;
            }

            foreach ([...self::ofTable($declaration, $facts), ...self::ofUnheld($declaration, $facts)] as $violation) {
                $violations[] = $table . ': ' . $violation;
            }
        }

        return $violations;
    }

    /**
     * @return list<string>
     */
    private static function ofTable(TenancyDeclaration $declaration, TenancyTableFacts $facts): array
    {
        return match ($declaration->verdict) {
            self::TENANT_OWNED => self::ofTenantOwned($declaration, $facts),
            self::SHARED_LOG => self::ofSharedLog($declaration, $facts),
            self::PLATFORM => [] === $declaration->clauses ? ['`platform` needs its reason.'] : [],
            self::IDENTITY => [],
            default => [\sprintf('unknown verdict "%s".', $declaration->verdict)],
        };
    }

    /**
     * A row that names an organization is held by a policy, or its line says why nothing holds it.
     *
     * @return list<string>
     */
    private static function ofUnheld(TenancyDeclaration $declaration, TenancyTableFacts $facts): array
    {
        $explained = TenancyPolicyClauses::columnsWithoutAPolicy($declaration);
        $there = self::hasPolicy($declaration) || null !== self::organizationColumn($declaration)
            ? []
            : \array_values(\array_intersect(TenancyPolicyClauses::ORGANIZATION_COLUMNS, \array_keys($facts->columns)));
        $violations = [];

        foreach (\array_diff($there, $explained) as $column) {
            $violations[] = \sprintf(
                'nothing holds its `%1$s`: isolate it, or say why with `%1$s without a policy: <reason>`.',
                $column,
            );
        }

        foreach (\array_diff($explained, $there) as $column) {
            $violations[] = \sprintf('it has no `%s` that nothing holds; drop the clause.', $column);
        }

        return $violations;
    }

    /**
     * @return list<string>
     */
    private static function ofTenantOwned(TenancyDeclaration $declaration, TenancyTableFacts $facts): array
    {
        $said = TenancyPolicyClauses::of($declaration);
        [$allowed, $violations] = self::globalUniques($said->rest, $facts);
        $violations = [...$violations, ...self::disagreeOnPolicies($said, $facts)];
        $missing = self::missingFrom($facts, $allowed, null !== $said->nobodysKeyColumn);

        // The policies of a table with rows of nobody hold those of the organizations too.
        if (!$facts->holdsRowsToOrganization && null === $facts->nobodysKeyColumn) {
            $missing[] = 'no forced row-level security policy on the organization.';
        }

        return [...$violations, ...$missing];
    }

    /** The column that holds the organization of a row, or `null` where the line names none. */
    public static function organizationColumn(TenancyDeclaration $declaration): ?string
    {
        if (self::TENANT_OWNED === $declaration->verdict) {
            return self::COLUMN;
        }

        foreach (self::SHARED_LOG === $declaration->verdict ? $declaration->clauses : [] as $clause) {
            if (1 === \preg_match(self::SCOPED_LOG, $clause, $match)) {
                return $match[1];
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private static function disagreeOnPolicies(TenancyPolicyClauses $said, TenancyTableFacts $facts): array
    {
        $violations = [];

        if ($said->provenKeyColumns !== $facts->provenKeyColumns) {
            $violations[] = \sprintf(
                'the line says a proven key reads it by [%s], and its policies say [%s].',
                \implode(', ', $said->provenKeyColumns),
                \implode(', ', $facts->provenKeyColumns),
            );
        }

        if ($said->nobodysKeyColumn !== $facts->nobodysKeyColumn) {
            $violations[] = \sprintf(
                'the line says a proven key shows its rows of nobody by [%s], and its policies say [%s].',
                $said->nobodysKeyColumn ?? '',
                $facts->nobodysKeyColumn ?? '',
            );
        }

        return $violations;
    }

    /** Whether the line promises that the database itself holds the table's rows to an organization. */
    public static function hasPolicy(TenancyDeclaration $declaration): bool
    {
        return match ($declaration->verdict) {
            self::TENANT_OWNED => true,
            self::SHARED_LOG => \in_array(self::LOG_POLICY, $declaration->clauses, true),
            default => false,
        };
    }

    /**
     * Everything that stands between a table and being scoped to an organization.
     *
     * @param list<string> $allowed         unique indexes the line declares global
     * @param bool         $hasRowsOfNobody whether the line says some rows have no organization
     *
     * @return list<string>
     */
    private static function missingFrom(TenancyTableFacts $facts, array $allowed, bool $hasRowsOfNobody): array
    {
        $missing = [];

        if (['type' => 'uuid', 'nullable' => $hasRowsOfNobody] !== ($facts->columns[self::COLUMN] ?? null)) {
            $missing[] = $hasRowsOfNobody
                ? 'no `organization_id uuid` that may be null.'
                : 'no `organization_id uuid NOT NULL`.';
        }

        if (!$facts->referencesOrganization) {
            $missing[] = 'no foreign key to `organization`.';
        }

        if (!$facts->hasOrganizationLedIndex) {
            $missing[] = 'no index led by `organization_id`.';
        }

        foreach (\array_diff($facts->uniquesWithoutOrganization, $allowed) as $index) {
            $missing[] = \sprintf('unique index `%s` omits the organization and is not declared global.', $index);
        }

        if (false === $facts->entityFixesOrganization) {
            $missing[] = 'its entity holds no readonly `$organizationId`.';
        }

        return $missing;
    }

    /**
     * @return array{list<string>, list<string>} the indexes declared global, and what is wrong with the clauses
     */
    private static function globalUniques(TenancyDeclaration $declaration, TenancyTableFacts $facts): array
    {
        $allowed = [];
        $violations = [];

        foreach ($declaration->clauses as $clause) {
            $matched = \preg_match('/^' . self::GLOBAL_UNIQUE . '(\S+): (.+)$/', $clause, $parts);

            if (1 !== $matched) {
                $violations[] = \sprintf('unknown clause "%s".', $clause);

                continue;
            }

            if (!\in_array($parts[1], $facts->uniquesWithoutOrganization, true)) {
                $violations[] = \sprintf('no unique index `%s` omits the organization; drop the clause.', $parts[1]);
            }

            $allowed[] = $parts[1];
        }

        return [$allowed, $violations];
    }

    /**
     * @return list<string>
     */
    private static function ofSharedLog(TenancyDeclaration $declaration, TenancyTableFacts $facts): array
    {
        if ([] === $declaration->clauses) {
            return ['`shared-log` states how its rows reach an organization.'];
        }

        $violations = [];

        foreach ($declaration->clauses as $clause) {
            if (1 !== \preg_match('/^(\S+) nullable\b(.*)$/', $clause, $parts)) {
                continue;
            }

            if ('' !== $parts[2]) {
                $violations[] = \sprintf('"%s" says more than its column; put the rest in a clause.', $clause);
            }

            if (['type' => 'uuid', 'nullable' => true] !== ($facts->columns[$parts[1]] ?? null)) {
                $violations[] = \sprintf('no nullable uuid column `%s`.', $parts[1]);
            }
        }

        return [...$violations, ...self::ofScopedLog($declaration, $facts)];
    }

    /**
     * A log that carries the organization holds rows an organization reads, so it owes what a tenant's table does.
     * What differs is that a row may belong to nobody, and its policy says what becomes of that one.
     *
     * @return list<string>
     */
    private static function ofScopedLog(TenancyDeclaration $declaration, TenancyTableFacts $facts): array
    {
        $violations = [];
        $isHeld = \in_array(self::LOG_POLICY, $declaration->clauses, true);

        $column = self::organizationColumn($declaration);

        if (null !== $column) {
            if (!$facts->referencesOrganization) {
                $violations[] = 'no foreign key to `organization`.';
            }

            if (!$facts->hasOrganizationLedIndex) {
                $violations[] = \sprintf('no index led by `%s`.', $column);
            }

            if (!$isHeld) {
                $violations[] = \sprintf("its rows are an organization's, so it says `%s`.", self::LOG_POLICY);
            }
        }

        if ($isHeld && !$facts->holdsSharedRows) {
            $violations[] = 'no forced row-level security policy that admits rows of nobody.';
        }

        return $violations;
    }
}
