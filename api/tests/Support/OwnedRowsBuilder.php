<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

/**
 * Which owned tables the query-builder calls of one method reach without naming the organization.
 *
 * Every source of a query owes a condition of its own, `<alias>.organizationId = :organizationId`, or the column's own
 * name where the builder is DBAL's, whoever made it. A source nobody can read, a constant or a variable where a class
 * is expected, is refused as if it were owned.
 *
 * @internal test support
 */
final readonly class OwnedRowsBuilder
{
    private const array STARTS = ['from', 'update', 'delete', 'insert'];

    private const array JOINS = ['join', 'innerJoin', 'leftJoin', 'rightJoin'];

    /** Calls that undo a condition already set. */
    private const array WIDENS = ['orWhere', 'resetDQLPart', 'resetDQLParts'];

    private const string CONDITION = '/^[\s(]*(\w+)\.(?:organizationId|organization_id)\s*=\s*:organizationId[\s)]*$/';

    /**
     * @param array<string, string> $owned the table by each name a call may give it: itself, or its entity's
     */
    public function __construct(
        private SignificantPhpTokens $tokens,
        private OwnedEntityNames $entities,
        private array $owned,
        private OwnedArgument $argument,
    ) {
    }

    /**
     * @param array<int, string> $calls the method each call names, by where the name is
     * @param array<int, string> $texts what its strings spell, by where they begin
     *
     * @return list<string>
     */
    public function violationsIn(array $calls, array $texts): array
    {
        $violations = [];
        $sources = $this->sourcesIn($calls);
        $conditions = $this->conditionsIn($texts);

        foreach ($sources as $call => [$table, $alias]) {
            $own = \array_find_key(
                $conditions,
                static fn (array $condition): bool => $alias === $condition[0]
                    && \in_array($condition[1], [null, $call], true),
            );

            if (null === $own) {
                $violations[] = \sprintf('queries %s without `organizationId = :organizationId`', $table);

                continue;
            }

            unset($conditions[$own]);
        }

        if ([] !== $sources && $this->dropsAConditionIn($calls)) {
            $violations[] = 'widens or replaces the condition of a query over an owned table';
        }

        return $violations;
    }

    /**
     * @param array<int, string> $calls
     *
     * @return array<int, array{string, string|null}> the table and the alias of each source, by the call that adds it
     */
    private function sourcesIn(array $calls): array
    {
        $sources = [];

        foreach ($calls as $call => $name) {
            $arguments = $this->tokens->argumentsAt($call + 1);
            $source = match (true) {
                [] === $arguments => null,
                'createQueryBuilder' === $name => $this->ownSourceAliasedAt($arguments[0]),
                \in_array($name, [...self::STARTS, ...self::JOINS], true) => $this->sourceGivenTo($name, $arguments),
                default => null,
            };

            if (null !== $source) {
                $sources[$call] = $source;
            }
        }

        return $sources;
    }

    /**
     * A repository's own builder takes the alias alone, and its entity is the one its source names.
     *
     * @return array{string, string|null}|null
     */
    private function ownSourceAliasedAt(int $argument): ?array
    {
        $table = $this->entities->anywhere($this->tokens);

        return null === $table ? null : [$table, $this->argument->literalAt($argument)];
    }

    /**
     * @param non-empty-list<int> $arguments
     *
     * @return array{string, string|null}|null
     */
    private function sourceGivenTo(string $name, array $arguments): ?array
    {
        $alias = isset($arguments[1]) ? $this->argument->literalAt($arguments[1]) : null;
        $isAJoin = \in_array($name, self::JOINS, true);
        $table = $this->argument->tableAt($arguments[0]);

        // The connection's own builder names a table in a string. Its join names it second, and the alias third.
        $named = $this->owned[$this->argument->literalAt($arguments[0]) ?? ''] ?? null;
        $joined = $isAJoin ? $this->owned[$alias ?? ''] ?? null : null;

        return match (true) {
            null !== $named => [$named, $alias],
            null !== $joined => [$joined, isset($arguments[2]) ? $this->argument->literalAt($arguments[2]) : null],
            null === $table && (null !== $alias || (isset($arguments[1]) && ('from' === $name || $isAJoin))) => [
                'an entity nobody can read', null,
            ],
            null === $table, '' === $table => null,
            default => [$table, $alias],
        };
    }

    /**
     * The conditions no `OR` and no `NOT` weakens. One in a join limits that join alone.
     *
     * @param array<int, string> $texts
     *
     * @return list<array{string, int|null}> the alias of each, and the join it is in
     */
    private function conditionsIn(array $texts): array
    {
        $conditions = [];

        foreach ($texts as $start => $text) {
            $callee = $this->tokens->calleeAt($start);
            $isAJoin = \in_array($this->tokens->textAt($callee), self::JOINS, true);

            if (
                (!$isAJoin && !\in_array($this->tokens->textAt($callee), ['where', 'andWhere'], true))
                || 1 === \preg_match('/\b(?:OR|NOT)\b/i', $text)
            ) {
                continue;
            }

            foreach (\preg_split('/\bAND\b/i', $text) ?: [] as $condition) {
                if (1 === \preg_match(self::CONDITION, $condition, $match)) {
                    $conditions[] = [$match[1], $isAJoin ? $callee : null];
                }
            }
        }

        return $conditions;
    }

    /**
     * `where()` replaces what an earlier one set, so a method may call it once for each query it starts.
     *
     * @param array<int, string> $calls
     */
    private function dropsAConditionIn(array $calls): bool
    {
        $count = \array_count_values($calls);
        $queries = ($count['createQueryBuilder'] ?? 0)
            ?: ($count['from'] ?? 0) + ($count['update'] ?? 0) + ($count['delete'] ?? 0);

        return [] !== \array_intersect($calls, self::WIDENS) || ($count['where'] ?? 0) > \max(1, $queries);
    }
}
