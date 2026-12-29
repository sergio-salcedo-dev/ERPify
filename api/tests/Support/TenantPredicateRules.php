<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

/**
 * Which methods of a source reach a tenant-owned table without naming the organization: the queries built over an
 * entity, the loads by id alone, and the statements written in SQL or DQL.
 *
 * Read from tokens, so a predicate written in a comment is no predicate, and refusing whatever it cannot read. What it
 * does not see at all is the header of `api/.tenant-bypass-allowlist`.
 *
 * @internal test support
 */
final readonly class TenantPredicateRules
{
    /** @var array<string, string> the table by its own name and by its entity's */
    private array $owned;

    /**
     * @param list<string>          $tables   the tenant-owned tables that are isolated already
     * @param array<string, string> $entities the table of each mapped entity among them, by class name
     */
    public function __construct(array $tables, private array $entities)
    {
        $this->owned = [...\array_combine($tables, $tables), ...$entities];
    }

    /**
     * @return array<string, list<string>> what is wrong, by the method it is wrong in
     */
    public function violationsIn(string $source): array
    {
        $tokens = new SignificantPhpTokens($source);
        $entityNames = new OwnedEntityNames($source, $this->entities);
        $units = new PhpTextUnits($tokens, $entityNames);
        $argument = new OwnedArgument($tokens, $entityNames, $this->owned);
        $builder = new OwnedRowsBuilder($tokens, $entityNames, $this->owned, $argument);
        $constants = new ConditionsInAConstant($tokens);
        $loads = new OwnedRowsLoads($tokens, $entityNames, $argument);
        $statement = new OwnedRowsStatement($this->owned);
        $violations = [];

        foreach (PhpMethodTokens::of($tokens) as $method => $indices) {
            $texts = $units->in($indices);
            $calls = $this->callsIn($tokens, $indices);
            $found = [
                ...$loads->violationsIn($indices, $calls),
                ...$builder->violationsIn($calls, $texts + $constants->in($calls)),
            ];

            foreach ($texts as $text) {
                foreach ($statement->unscopedIn($text) as $table) {
                    $found[] = \sprintf('a statement over %s without `organization_id = :value`', $table);
                }
            }

            if ([] !== $found) {
                $violations[$method] = $found;
            }
        }

        return $violations;
    }

    /**
     * @param list<int> $indices
     *
     * @return array<int, string> the method each call names, by where the name is
     */
    private function callsIn(SignificantPhpTokens $tokens, array $indices): array
    {
        $calls = [];

        foreach ($indices as $index) {
            if ($tokens->isMethodCallAt($index)) {
                $calls[$index + 1] = $tokens->textAt($index + 1);
            }
        }

        return $calls;
    }
}
