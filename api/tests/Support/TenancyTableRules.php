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
        [$allowed, $violations] = self::globalUniques($declaration, $facts);
        $missing = self::missingFrom($facts, $allowed);

        if ($declaration->isOwed()) {
            return [] === $missing
                ? [...$violations, 'it is scoped, so the `unscoped until` suffix is stale.']
                : $violations;
        }

        return [...$violations, ...$missing];
    }

    /**
     * Everything that stands between a table and being scoped to an organization.
     *
     * @param list<string> $allowed unique indexes the line declares global
     *
     * @return list<string>
     */
    private static function missingFrom(TenancyTableFacts $facts, array $allowed): array
    {
        $missing = [];

        if (['type' => 'uuid', 'nullable' => false] !== ($facts->columns[self::COLUMN] ?? null)) {
            $missing[] = 'no `organization_id uuid NOT NULL`.';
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
