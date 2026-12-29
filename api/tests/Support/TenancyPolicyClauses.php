<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

use Erpify\Shared\Tenancy\Infrastructure\Registry\TenancyDeclaration;

/**
 * What a line of the registry of tables says about the table's policies: that one is still owed, which columns a
 * proven key reads it by, and which one shows a row of nobody; and the line without the clauses that say it.
 *
 * @internal test support
 */
final readonly class TenancyPolicyClauses
{
    private const string NO_POLICY = '/^no policy until mt-\d+: .+$/';

    private const string ROWS_OF_NOBODY = '/^with rows of nobody, shown by proven key (?<column>\w+): .+$/';

    private const string READ_BY_PROVEN_KEY = '/^read by proven key (?<columns>\w+(?:, \w+)*): .+$/';

    /**
     * @param list<string> $provenKeyColumns
     */
    private function __construct(
        public TenancyDeclaration $rest,
        public bool $policyIsOwed,
        public array $provenKeyColumns,
        public ?string $nobodysKeyColumn,
    ) {
    }

    public static function of(TenancyDeclaration $declaration): self
    {
        $policyIsOwed = false;
        $provenKeyColumns = [];
        $nobodysKeyColumn = null;
        $rest = [];

        foreach ($declaration->clauses as $clause) {
            if (1 === \preg_match(self::NO_POLICY, $clause)) {
                $policyIsOwed = true;

                continue;
            }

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
            new TenancyDeclaration($declaration->verdict, $rest, $declaration->owedTo),
            $policyIsOwed,
            $provenKeyColumns,
            $nobodysKeyColumn,
        );
    }
}
