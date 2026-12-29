<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

/**
 * Which owned tables one SQL or DQL statement reaches without comparing their organization with a bound value.
 *
 * It does not parse: it looks for a table in every place a table is named, and asks each one for a comparison of its
 * own, `<alias>.organization_id = :value`, or `tenant_id`, which is how the event log names the column, in a `WHERE` or
 * in the `ON` of its own join. Whatever it cannot attribute counts as missing, so an unusual but correct statement is
 * refused rather than an incorrect one let through.
 *
 * @internal test support
 */
final readonly class OwnedRowsStatement
{
    private const string NOT_AN_ALIAS = '(?!(?:AS|WHERE|ON|SET|WITH|JOIN|LEFT|RIGHT|INNER|CROSS|FULL|NATURAL|USING|'
        . 'ORDER|GROUP|HAVING|LIMIT|OFFSET|FETCH|RETURNING|VALUES|SELECT|UNION|FOR|DEFAULT|CASCADE|RESTART|WINDOW)\b)';

    private const string COMPARISON = '/(?<![\w."])(?:"?(\w+)"?\.)?"?(?:organization_id|organizationId|tenant_id)"?'
        . '\s*=\s*(?:CAST\(\s*)?(?::\w+|\?)/i';

    private const string NAMES_A_SOURCE = '/\b(?:FROM|JOIN|INTO|UPDATE|USING)\b/i';

    private string $names;

    /**
     * @param array<string, string> $owned the table by each name a statement may give it: itself, or its entity's
     */
    public function __construct(private array $owned)
    {
        $this->names = \implode('|', \array_map(
            static fn (string $name): string => \preg_quote($name, '/'),
            \array_keys($owned),
        ));
    }

    /**
     * @return list<string> the table of each source that names no organization
     */
    public function unscopedIn(string $statement): array
    {
        $sql = $this->withoutWhatIsNoCondition($statement);
        $comparisons = $this->comparisonsIn($sql);
        $unscoped = [];

        foreach ($this->sourcesIn($sql) as $source) {
            if ($this->isAnInsertNamingItsOwner($source)) {
                continue;
            }

            $own = $this->comparisonFor($source, $comparisons, $sql);

            if (null === $own) {
                $unscoped[] = $source['table'];

                continue;
            }

            unset($comparisons[$own]);
        }

        return $unscoped;
    }

    /** A comment, what a `SET` assigns and a negated comparison all spell the predicate without filtering a row. */
    private function withoutWhatIsNoCondition(string $statement): string
    {
        return (string) \preg_replace(
            [
                '~/\*.*?\*/~s',
                '/--[^\n]*/',
                '/\bSET\b.*?(?=\bWHERE\b|\bFROM\b|\bRETURNING\b|$)/is',
                '/\bNOT[\s(]+[\w."]+\s*=/i',
            ],
            [' ', ' ', 'SET ', 'NOT '],
            $statement,
        );
    }

    /**
     * @return list<array{table: string, alias: string, rest: string, end: int}>
     */
    private function sourcesIn(string $sql): array
    {
        $before = 1 === \preg_match('/\b(?:FROM|JOIN|USING|TRUNCATE)\b/i', $sql) ? '|,\s*|\(\s*' : '';
        $pattern = '/(?:\b(?:FROM|JOIN|INTO|UPDATE|DELETE|USING|TABLE|TRUNCATE)\s+' . $before . ')(?:ONLY\s+)?'
            . '(?:"?\w+"?\s*\.\s*)?"?(' . $this->names . ')(?![\w\\\])"?(?:\s+(?:AS\s+)?"?' . self::NOT_AN_ALIAS
            . '(\w+)"?)?/i';
        \preg_match_all($pattern, $sql, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $sources = [];

        foreach ($matches as $match) {
            $name = $match[1][0] ?? '';
            $end = ($match[0][1] ?? 0) + \strlen($match[0][0] ?? '');
            $sources[] = [
                'table' => $this->owned[$name] ?? $this->owned[\strtolower($name)] ?? $name,
                'alias' => $match[2][0] ?? $name,
                'rest' => \substr($sql, $end),
                'end' => $end,
            ];
        }

        return $sources;
    }

    /**
     * An insert compares nothing: it names the column it writes, and an upsert may only meet a row of the same owner.
     *
     * @param array{table: string, alias: string, rest: string, end: int} $source
     */
    private function isAnInsertNamingItsOwner(array $source): bool
    {
        $meetsAnyRow = '/\bON\s+CONFLICT\b(?!\s*\([^)]*\b(?:organization_id|tenant_id)\b).*\bDO\s+UPDATE\b/is';

        return 1 === \preg_match('/^\s*\([^)]*\b(?:organization_id|tenant_id)\b[^)]*\)/i', $source['rest'])
            && 1 !== \preg_match($meetsAnyRow, $source['rest']);
    }

    /**
     * @return array<int, string|null> the qualifier of each comparison, by where it is
     */
    private function comparisonsIn(string $sql): array
    {
        \preg_match_all(self::COMPARISON, $sql, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $comparisons = [];

        foreach ($matches as $match) {
            $qualifier = $match[1][0] ?? '';
            $comparisons[$match[0][1]] = '' === $qualifier ? null : $qualifier;
        }

        return $comparisons;
    }

    /**
     * An unqualified column is only this table's when the statement has no other, and one in the `ON` of a later join
     * limits that join and not this table.
     *
     * @param array{table: string, alias: string, rest: string, end: int} $source
     * @param array<int, string|null>                                     $comparisons
     */
    private function comparisonFor(array $source, array $comparisons, string $sql): ?int
    {
        $isTheOnlySource = 1 >= \preg_match_all(self::NAMES_A_SOURCE, $sql);

        foreach ($comparisons as $offset => $qualifier) {
            $between = \substr($sql, $source['end'], \max(0, $offset - $source['end']));
            $isOfAnotherJoin = 1 === \preg_match('/\bJOIN\b/i', $between)
                && 1 !== \preg_match('/\bWHERE\b/i', $between);

            if (
                $offset >= $source['end']
                && !$isOfAnotherJoin
                && (null === $qualifier ? $isTheOnlySource : 0 === \strcasecmp($qualifier, $source['alias']))
            ) {
                return $offset;
            }
        }

        return null;
    }
}
