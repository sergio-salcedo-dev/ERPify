<?php

declare(strict_types=1);

namespace Erpify\Tests\Support;

use Erpify\Shared\Tenancy\Infrastructure\Registry\TenancyDeclaration;
use RuntimeException;

/**
 * The sorts and the id filters every searchable repository declares, read off its source, against the clauses of
 * `api/.tenant-isolation-policy` that walk and filter by them.
 *
 * @internal test support
 */
final class TenantRouteSourceMaps
{
    /** The literal map of filterable fields, up to the bracket that closes it on a line of its own. */
    private const string FIELD_MAP = '/new SearchFieldMap\(\[(|.*?\n\s*)\]\)/s';

    /** One field of it. */
    private const string FIELD = "/'(\\w+)'\\s*=>\\s*new FieldMapping\\(((?:[^()]|\\((?:[^()]|\\([^()]*\\))*\\))*)\\)/";

    /** The literal map a searchable repository declares its sorts in, up to its closing bracket. */
    private const string SORT_MAP = '/new SortFieldMap\(\[(.*?)\]\)/s';

    /**
     * Every sort a searchable repository declares is walked by some collection, and the other way round.
     *
     * @param array<string, TenancyDeclaration> $registry
     * @param list<list<string>>                $sortMaps one per `SortFieldMap` of the source
     *
     * @return list<string>
     */
    public static function sortViolations(array $registry, array $sortMaps): array
    {
        $walked = [];

        foreach ($registry as $declaration) {
            foreach (TenantRouteRules::probes($declaration) as $probe) {
                if (TenantRouteProbe::COLLECTION === $probe->kind) {
                    $walked[] = $probe->sorts;
                }
            }
        }

        return self::multisetViolations('the collections walk the sorts', $walked, $sortMaps);
    }

    /**
     * Every filter a searchable repository declares over an id has a clause, and the other way round.
     *
     * @param array<string, TenancyDeclaration> $registry
     * @param list<list<string>>                $idFilters one list per `SearchFieldMap` of the source
     *
     * @return list<string>
     */
    public static function filterViolations(array $registry, array $idFilters): array
    {
        $probed = \array_map(
            self::filtersOf(...),
            \array_values($registry),
        );

        return self::multisetViolations(
            'the lines filter by the ids',
            \array_values(\array_filter($probed)),
            \array_values(\array_filter($idFilters)),
        );
    }

    /**
     * @param list<string> $sources PHP sources
     *
     * @return list<list<string>> the fields of each map that hold an id
     */
    public static function idFiltersIn(array $sources): array
    {
        $filters = [];

        foreach ($sources as $source) {
            \preg_match_all(self::FIELD_MAP, $source, $literals);

            if (\substr_count($source, 'new SearchFieldMap(') !== \count($literals[1])) {
                throw new RuntimeException('A `SearchFieldMap` is not built from a literal list of fields.');
            }

            foreach ($literals[1] as $literal) {
                \preg_match_all(self::FIELD, $literal, $fields, PREG_SET_ORDER);

                if (\substr_count($literal, 'new FieldMapping(') !== \count($fields)) {
                    throw new RuntimeException('A field of a `SearchFieldMap` could not be read.');
                }

                $filters[] = \array_values(\array_map(
                    static fn (array $field): string => $field[1],
                    \array_filter(
                        $fields,
                        static fn (array $field): bool => \str_contains($field[2], 'requiresUuidValues: true'),
                    ),
                ));
            }
        }

        return $filters;
    }

    /**
     * @param list<string> $sources PHP sources
     *
     * @return list<list<string>> the sorts of each map declared in them
     */
    public static function sortMapsIn(array $sources): array
    {
        $maps = [];

        foreach ($sources as $source) {
            \preg_match_all(self::SORT_MAP, $source, $literals);

            // A map built any other way would leave the universe without a trace.
            if (\substr_count($source, 'new SortFieldMap(') !== \count($literals[1])) {
                throw new RuntimeException('A `SortFieldMap` is not built from a literal list of sorts.');
            }

            foreach ($literals[1] as $literal) {
                \preg_match_all("/'(\\w+)'\\s*=>/", $literal, $names);
                $maps[] = $names[1];
            }
        }

        return $maps;
    }

    /**
     * Compared as multisets, because two repositories may declare the same names and each owes a line.
     *
     * @param list<list<string>> $inLines
     * @param list<list<string>> $inSource
     *
     * @return list<string>
     */
    private static function multisetViolations(string $subject, array $inLines, array $inSource): array
    {
        $lines = \array_map(self::sorted(...), $inLines);
        $source = \array_map(self::sorted(...), $inSource);
        \sort($lines);
        \sort($source);

        return $lines === $source ? [] : [\sprintf(
            '%s [%s] and the repositories declare [%s].',
            $subject,
            \implode(' | ', $lines),
            \implode(' | ', $source),
        )];
    }

    /**
     * @param list<string> $names
     */
    private static function sorted(array $names): string
    {
        \sort($names);

        return \implode(',', $names);
    }

    /**
     * @return list<string>
     */
    private static function filtersOf(TenancyDeclaration $line): array
    {
        $fields = [];

        foreach (TenantRouteRules::probes($line) as $probe) {
            if (TenantRouteProbe::FILTER === $probe->kind) {
                $fields[] = $probe->subject;
            }
        }

        return $fields;
    }
}
