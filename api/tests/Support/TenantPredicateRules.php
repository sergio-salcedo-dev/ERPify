<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

/**
 * Which statements of a source reach a tenant-owned table without naming the organization: the queries built over
 * an entity, the loads by id alone, and the raw SQL.
 *
 * Read from tokens, so a predicate written in a comment is no predicate. A query is read as the whole method that
 * builds it, because a builder is assembled over several statements; raw SQL as the one PHP statement holding it.
 *
 * @internal test support
 */
final readonly class TenantPredicateRules
{
    private const array BUILDS_A_QUERY = ['createQueryBuilder', 'createQuery'];

    /** A lookup that takes the entity and an id, or the way to one. */
    private const array LOADS_WITHOUT_A_QUERY = ['find', 'getReference', 'getPartialReference', 'getRepository'];

    private const array NAMES_A_TABLE = [
        'insert', 'update', 'delete', 'from', 'join', 'innerJoin', 'leftJoin', 'rightJoin',
    ];

    private const string ORM_PREDICATE = '/\.organizationId\s*=\s*:organizationId\b/';

    private const string SQL_PREDICATE = '/\borganization_id"?\s*(?:=|IN\b)/i';

    /** Where the constants and properties of a class sit, which no method encloses. */
    private const string CLASS_BODY = 'class body';

    /**
     * @param list<string>          $tables   the tenant-owned tables that are isolated already
     * @param array<string, string> $entities the table of each mapped entity among them, by class name
     */
    public function __construct(private array $tables, private array $entities)
    {
    }

    /**
     * @return array<string, list<string>> what is wrong, by the method it is wrong in
     */
    public function violationsIn(string $source): array
    {
        $tokens = new SignificantPhpTokens($source);
        $entityNames = new OwnedEntityNames($source, $this->entities);
        $violations = [];

        foreach ($this->methodsOf($tokens) as $method => $indices) {
            $found = [
                ...$this->ormViolations($tokens, $indices, $entityNames),
                ...$this->sqlViolations($tokens, $indices),
            ];

            if ([] !== $found) {
                $violations[$method] = $found;
            }
        }

        return $violations;
    }

    /**
     * @return array<string, list<int>> the tokens of each method, by its name
     */
    private function methodsOf(SignificantPhpTokens $tokens): array
    {
        $methods = [];
        $current = self::CLASS_BODY;

        foreach ($tokens->indices() as $index) {
            if (T_FUNCTION === $tokens->idAt($index) && T_STRING === $tokens->idAt($index + 1)) {
                $current = $tokens->textAt($index + 1);
            }

            $methods[$current][] = $index;
        }

        return $methods;
    }

    /**
     * @param list<int> $indices
     *
     * @return list<string>
     */
    private function ormViolations(SignificantPhpTokens $tokens, array $indices, OwnedEntityNames $entityNames): array
    {
        $violations = [];
        $queries = 0;
        $namesAnyClass = false;
        $owned = null;

        foreach ($indices as $index) {
            $namesAnyClass = $namesAnyClass || T_CLASS === $tokens->idAt($index);
            $entity = $entityNames->at($tokens, $index);
            $owned ??= $entity;

            if ($tokens->isMethodCallAt($index)) {
                $queries += (int) \in_array($tokens->textAt($index + 1), self::BUILDS_A_QUERY, true);
            }

            if (null === $entity) {
                continue;
            }

            $violations = [...$violations, ...$this->loadsById($tokens->textAt($tokens->calleeAt($index)), $entity)];
        }

        // A builder over a class the method does not name is read as one over the entity the file does name.
        $owned ??= $namesAnyClass ? null : $entityNames->anywhere($tokens);
        $predicates = \preg_match_all(self::ORM_PREDICATE, $this->literals($tokens, $indices));

        if (null !== $owned && $queries > $predicates) {
            $violations[] = \sprintf('queries %s without `organizationId = :organizationId`', $owned);
        }

        return $violations;
    }

    /**
     * @return list<string>
     */
    private function loadsById(string $callee, string $entity): array
    {
        return match (true) {
            \in_array($callee, self::LOADS_WITHOUT_A_QUERY, true) => [
                \sprintf('%s() reaches %s by id alone', $callee, $entity),
            ],
            '__construct' === $callee => [\sprintf('inherits find() and findBy() over %s', $entity)],
            default => [],
        };
    }

    /**
     * @param list<int> $indices
     *
     * @return list<string>
     */
    private function sqlViolations(SignificantPhpTokens $tokens, array $indices): array
    {
        $violations = [];

        foreach ($this->statementsOf($tokens, $indices) as $statement) {
            $sql = $this->literals($tokens, $statement);
            $table = $this->tableIn($sql) ?? $this->tableNamedToTheConnection($tokens, $statement);

            if (null !== $table && !$this->namesTheOrganization($sql)) {
                $violations[] = \sprintf('raw SQL over %s without `organization_id`', $table);
            }
        }

        return $violations;
    }

    /** An insert names the column it writes; anything else has to compare it. */
    private function namesTheOrganization(string $sql): bool
    {
        return 1 === \preg_match(self::SQL_PREDICATE, $sql)
            || (1 === \preg_match('/\bINSERT\s+INTO\b/i', $sql) && \str_contains($sql, 'organization_id'));
    }

    private function tableIn(string $sql): ?string
    {
        $pattern = '/\b(?:FROM|JOIN|INTO|UPDATE|USING|TRUNCATE(?:\s+TABLE)?)\s+(?:ONLY\s+)?(?:public\.)?"?('
            . \implode('|', \array_map(\preg_quote(...), $this->tables)) . ')\b/i';

        return 1 === \preg_match($pattern, $sql, $match) ? $match[1] ?? null : null;
    }

    /**
     * @param list<int> $statement
     */
    private function tableNamedToTheConnection(SignificantPhpTokens $tokens, array $statement): ?string
    {
        foreach ($statement as $index) {
            $table = $this->literalAt($tokens, $index);

            if (
                \in_array($table, $this->tables, true)
                && \in_array($tokens->textAt($tokens->calleeAt($index)), self::NAMES_A_TABLE, true)
            ) {
                return $table;
            }
        }

        return null;
    }

    /**
     * @param list<int> $indices
     *
     * @return list<list<int>>
     */
    private function statementsOf(SignificantPhpTokens $tokens, array $indices): array
    {
        $statements = [[]];

        foreach ($indices as $index) {
            $statements[\count($statements) - 1][] = $index;

            if (';' === $tokens->textAt($index)) {
                $statements[] = [];
            }
        }

        return $statements;
    }

    /**
     * @param list<int> $indices
     */
    private function literals(SignificantPhpTokens $tokens, array $indices): string
    {
        return \implode("\n", \array_map(
            fn (int $index): string => $this->literalAt($tokens, $index),
            $indices,
        ));
    }

    private function literalAt(SignificantPhpTokens $tokens, int $index): string
    {
        return match ($tokens->idAt($index)) {
            T_CONSTANT_ENCAPSED_STRING => \substr($tokens->textAt($index), 1, -1),
            T_ENCAPSED_AND_WHITESPACE => $tokens->textAt($index),
            default => '',
        };
    }
}
