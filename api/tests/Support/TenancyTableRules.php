<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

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

    private const string GLOBAL_UNIQUE = 'global-unique ';

    private const string NO_POLICY = '/^no policy until mt-\d+: .+$/';

    private const string ROWS_OF_NOBODY = '/^with rows of nobody, shown by proven key (\w+): .+$/';

    private const string READ_BY_PROVEN_KEY = '/^read by proven key (\w+(?:, \w+)*): .+$/';

    /**
     * @param array<string, TenancyDeclaration> $declarations
     * @param array<string, TenancyTableFacts>  $tables
     *
     * @return list<string>
     */
    public static function violations(array $declarations, array $tables): array
    {
        $violations = TenancyRegistry::mismatches($declarations, \array_keys($tables));

        foreach ($tables as $table => $facts) {
            $declaration = $declarations[$table] ?? null;

            foreach (null === $declaration ? [] : self::ofTable($declaration, $facts) as $violation) {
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
     * @return list<string>
     */
    private static function ofTenantOwned(TenancyDeclaration $declaration, TenancyTableFacts $facts): array
    {
        [$declaration, $policyIsOwed] = self::withoutPolicyClause($declaration);
        [$declaration, $readBy] = self::withoutProvenKeyClause($declaration);
        [$declaration, $nobodysKey] = self::withoutRowsOfNobodyClause($declaration);
        [$allowed, $violations] = self::globalUniques($declaration, $facts);
        $violations = [...$violations, ...self::disagreeOnProvenKeys($readBy, $nobodysKey, $facts)];
        $missing = self::missingFrom($facts, $allowed, null !== $nobodysKey);
        $holdsRows = self::holdItsRows($facts);

        if ($policyIsOwed && $holdsRows) {
            $violations[] = 'it has its policy, so the `no policy until` clause is stale.';
        }

        if (!$policyIsOwed && !$holdsRows) {
            $missing[] = 'no forced row-level security policy on the organization.';
        }

        if ($declaration->isOwed()) {
            return [] === $missing
                ? [...$violations, 'it is scoped, so the `unscoped until` suffix is stale.']
                : $violations;
        }

        return [...$violations, ...$missing];
    }

    /** Whether the table's policies hold its rows to an organization, those that have one when some belong to nobody. */
    private static function holdItsRows(TenancyTableFacts $facts): bool
    {
        return $facts->holdsRowsToOrganization || null !== $facts->nobodysKeyColumn;
    }

    /**
     * @param list<string> $readBy     the columns the line says a proven key reads the table by
     * @param string|null  $nobodysKey the one it says shows a row of nobody
     *
     * @return list<string>
     */
    private static function disagreeOnProvenKeys(array $readBy, ?string $nobodysKey, TenancyTableFacts $facts): array
    {
        $violations = [];

        if ($readBy !== $facts->provenKeyColumns) {
            $violations[] = \sprintf(
                'the line says a proven key reads it by [%s], and its policies say [%s].',
                \implode(', ', $readBy),
                \implode(', ', $facts->provenKeyColumns),
            );
        }

        if ($nobodysKey !== $facts->nobodysKeyColumn) {
            $violations[] = \sprintf(
                'the line says a proven key shows its rows of nobody by [%s], and its policies say [%s].',
                $nobodysKey ?? '',
                $facts->nobodysKeyColumn ?? '',
            );
        }

        return $violations;
    }

    /** Whether the line promises that the database itself holds the table's rows to an organization. */
    public static function hasPolicy(TenancyDeclaration $declaration): bool
    {
        return self::TENANT_OWNED === $declaration->verdict
            && !$declaration->isOwed()
            && !self::withoutPolicyClause($declaration)[1];
    }

    /** The column a proven key shows the table's rows of nobody by; null for a table that has none. */
    public static function nobodysKeyColumn(TenancyDeclaration $declaration): ?string
    {
        return self::withoutRowsOfNobodyClause($declaration)[1];
    }

    /**
     * @return array{TenancyDeclaration, bool} the line without the clause that owes its policy, and whether it had one
     */
    private static function withoutPolicyClause(TenancyDeclaration $declaration): array
    {
        $rest = \array_values(\array_filter(
            $declaration->clauses,
            static fn (string $clause): bool => 1 !== \preg_match(self::NO_POLICY, $clause),
        ));

        return [
            new TenancyDeclaration($declaration->verdict, $rest, $declaration->owedTo),
            \count($rest) < \count($declaration->clauses),
        ];
    }

    /**
     * @return list<string> the columns the line says a proven key reads the table by
     */
    public static function provenKeyColumns(TenancyDeclaration $declaration): array
    {
        return self::withoutProvenKeyClause($declaration)[1];
    }

    /**
     * @return array{TenancyDeclaration, list<string>} the line without the clause that declares its read arm, and the
     *                                                 columns that clause names
     */
    private static function withoutProvenKeyClause(TenancyDeclaration $declaration): array
    {
        $columns = [];
        $rest = [];

        foreach ($declaration->clauses as $clause) {
            if (1 === \preg_match(self::READ_BY_PROVEN_KEY, $clause, $match)) {
                $columns = \explode(', ', $match[1]);

                continue;
            }

            $rest[] = $clause;
        }

        return [new TenancyDeclaration($declaration->verdict, $rest, $declaration->owedTo), $columns];
    }

    /**
     * @return array{TenancyDeclaration, string|null} the line without the clause that declares its rows of nobody, and
     *                                                the column that clause names
     */
    private static function withoutRowsOfNobodyClause(TenancyDeclaration $declaration): array
    {
        $column = null;
        $rest = [];

        foreach ($declaration->clauses as $clause) {
            if (1 === \preg_match(self::ROWS_OF_NOBODY, $clause, $match)) {
                $column = $match[1];

                continue;
            }

            $rest[] = $clause;
        }

        return [new TenancyDeclaration($declaration->verdict, $rest, $declaration->owedTo), $column];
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

        return $violations;
    }
}
