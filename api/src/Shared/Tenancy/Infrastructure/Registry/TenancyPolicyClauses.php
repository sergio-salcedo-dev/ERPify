<?php

declare(strict_types=1);

namespace Erpify\Shared\Tenancy\Infrastructure\Registry;

/**
 * What a line of the registry of tables says about the table's policies: which columns a proven key reads it
 * by, and which one shows a row of nobody; and the line without the clauses that say it.
 */
final readonly class TenancyPolicyClauses
{
    private const string ROWS_OF_NOBODY = '/^with rows of nobody, shown by proven key (?<column>\w+): .+$/';

    private const string READ_BY_PROVEN_KEY = '/^read by proven key (?<columns>\w+(?:, \w+)*): .+$/';

    private const string WITHOUT_A_POLICY = '/^(?<column>\w+) without a policy: .+$/';

    /** What a table may call the column that names the organization of a row. */
    public const array ORGANIZATION_COLUMNS = ['organization_id', 'tenant_id'];

    /**
     * @param list<string> $provenKeyColumns
     */
    private function __construct(
        public TenancyDeclaration $rest,
        public array $provenKeyColumns,
        public ?string $nobodysKeyColumn,
    ) {
    }

    public static function of(TenancyDeclaration $declaration): self
    {
        $provenKeyColumns = [];
        $nobodysKeyColumn = null;
        $rest = [];

        foreach ($declaration->clauses as $clause) {
            if (1 === \preg_match(self::READ_BY_PROVEN_KEY, $clause, $match)) {
                $provenKeyColumns = \explode(', ', $match['columns']);

                continue;
            }

            if (1 === \preg_match(self::ROWS_OF_NOBODY, $clause, $match)) {
                $nobodysKeyColumn = $match['column'];

                continue;
            }

            $rest[] = $clause;
        }

        return new self(
            new TenancyDeclaration($declaration->verdict, $rest),
            $provenKeyColumns,
            $nobodysKeyColumn,
        );
    }

    /**
     * @return list<string> the columns the line says name an organization and are held by nothing, each with its reason
     */
    public static function columnsWithoutAPolicy(TenancyDeclaration $declaration): array
    {
        $columns = [];

        foreach ($declaration->clauses as $clause) {
            if (1 === \preg_match(self::WITHOUT_A_POLICY, $clause, $match)) {
                $columns[] = $match['column'];
            }
        }

        return $columns;
    }
}
