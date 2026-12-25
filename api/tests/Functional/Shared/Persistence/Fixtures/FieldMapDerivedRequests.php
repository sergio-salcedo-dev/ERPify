<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Persistence\Fixtures;

use Erpify\Shared\Search\Domain\Filter;
use Erpify\Shared\Search\Domain\FilterOperator;
use Erpify\Shared\Search\Domain\Filters;
use Erpify\Shared\Search\Domain\NavigationDirection;
use Erpify\Shared\Search\Domain\PaginationMode;
use Erpify\Shared\Search\Domain\SearchCriteria;
use Erpify\Shared\Search\Domain\SortDirection;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\FieldMapping;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\SearchFieldMap;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\SortFieldMap;
use Erpify\Shared\Uuid\Domain\Uuid;
use PHPUnit\Framework\Assert;
use ReflectionClass;
use ReflectionNamedType;

/**
 * The search requests a keyset repository can be asked, derived from the field maps it builds: every
 * sortable field in both directions, every filterable field under every operator it admits, all of its
 * filters at once, and the requests that vary nothing but page size, pagination mode, navigation direction
 * or the cursor. Read off the repository rather than listed, so a field added to a map is driven from the
 * commit that adds it.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final class FieldMapDerivedRequests
{
    /**
     * @return array<string, SearchCriteria>
     */
    public static function for(object $repository): array
    {
        $requests = self::askingNothingOfAFieldMap();

        $sortable = \array_keys(self::sortPathsOf($repository));

        foreach ($sortable as $field) {
            foreach (SortDirection::cases() as $direction) {
                $requests[\sprintf('sorted by %s %s', $field, $direction->name)] = new SearchCriteria(
                    sort: $field,
                    direction: $direction,
                );
            }
        }

        $oneOfEach = [];

        foreach (self::filterableFieldsOf($repository) as $field => $mapping) {
            foreach (FilterOperator::cases() as $operator) {
                if (!$mapping->allows($operator)) {
                    continue;
                }

                $filter = self::filter($field, $mapping, $operator);
                $oneOfEach[$field] ??= $filter;
                $requests[\sprintf('filtered on %s %s', $field, $operator->value)] = new SearchCriteria(
                    filters: Filters::fromList([$filter]),
                );
            }
        }

        if ([] !== $oneOfEach) {
            $requests['every filter at once, sorted and sized'] = new SearchCriteria(
                limit: 7,
                filters: Filters::fromList(\array_values($oneOfEach)),
                sort: $sortable[0],
                direction: SortDirection::DESC,
            );
        }

        return $requests;
    }

    /**
     * The requests every repository can be asked whatever its field maps hold.
     *
     * @return array<string, SearchCriteria>
     */
    public static function askingNothingOfAFieldMap(): array
    {
        return [
            'bare' => new SearchCriteria(),
            'one row a page' => new SearchCriteria(limit: 1),
            'largest page' => new SearchCriteria(limit: SearchCriteria::MAX_LIMIT),
            'with a total' => new SearchCriteria(paginationMode: PaginationMode::DETAILED),
            'walking backwards' => new SearchCriteria(routingDirection: NavigationDirection::Before),
            'following a cursor' => new SearchCriteria(cursor: 'not-a-cursor-this-deployment-minted'),
        ];
    }

    private static function filter(string $field, FieldMapping $mapping, FilterOperator $operator): Filter
    {
        $value = match (true) {
            $mapping->requiresUuidValues => Uuid::generate(),
            $mapping->requiresDateTimeValues => '2031-05-06T07:08:09+00:00',
            default => 'acme',
        };

        return match ($operator) {
            FilterOperator::Eq => Filter::eq($field, $value),
            FilterOperator::In => Filter::in($field, [$value, $value]),
            FilterOperator::Contains => Filter::contains($field, $value),
            FilterOperator::Gt => Filter::gt($field, $value),
            FilterOperator::Gte => Filter::gte($field, $value),
            FilterOperator::Lt => Filter::lt($field, $value),
            FilterOperator::Lte => Filter::lte($field, $value),
        };
    }

    /**
     * The repository's sortable fields and the column path each orders by.
     *
     * @return non-empty-array<string, string>
     */
    public static function sortPathsOf(object $repository): array
    {
        $maps = self::mapsOf($repository, SortFieldMap::class);
        Assert::assertCount(1, $maps, \sprintf('%s must build its sort map in one method.', $repository::class));

        $paths = [];

        foreach (self::privateArray($maps[0], 'paths') as $field => $path) {
            Assert::assertIsString($path);
            $paths[(string) $field] = $path;
        }

        Assert::assertNotEmpty($paths, \sprintf('%s exposes no sortable field.', $repository::class));

        return $paths;
    }

    /**
     * @return array<string, FieldMapping>
     */
    private static function filterableFieldsOf(object $repository): array
    {
        $maps = self::mapsOf($repository, SearchFieldMap::class);

        if ([] === $maps) {
            // No method builds a filter map, so the repository has to say in so many words that it has none:
            // a map with fields written inline would otherwise go undriven in silence.
            Assert::assertStringContainsString(
                'newSearchFieldMap([])',
                self::codeOf($repository),
                \sprintf('%s must build its filter map in a method of its own.', $repository::class),
            );

            return [];
        }

        Assert::assertCount(1, $maps, \sprintf('%s must build its filter map in one method.', $repository::class));
        $fields = [];

        foreach (self::privateArray($maps[0], 'mappings') as $field => $mapping) {
            Assert::assertInstanceOf(FieldMapping::class, $mapping);
            $fields[(string) $field] = $mapping;
        }

        return $fields;
    }

    /**
     * The repository's source as code alone, without whitespace: comments are dropped and every string
     * literal is emptied, so neither can stand in for the expression a caller looks for.
     */
    private static function codeOf(object $repository): string
    {
        $code = '';

        $source = (string) \file_get_contents((string) (new ReflectionClass($repository))->getFileName());

        foreach (\token_get_all($source) as $token) {
            if (!\is_array($token)) {
                $code .= $token;

                continue;
            }

            $code .= match ($token[0]) {
                T_WHITESPACE, T_COMMENT, T_DOC_COMMENT => '',
                T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML => "''",
                default => $token[1],
            };
        }

        return $code;
    }

    /**
     * The field maps the repository builds in zero-argument methods of its own, read by return type.
     *
     * @template T of object
     *
     * @param class-string<T> $map
     *
     * @return list<T>
     */
    private static function mapsOf(object $repository, string $map): array
    {
        $maps = [];

        foreach ((new ReflectionClass($repository))->getMethods() as $method) {
            $returns = $method->getReturnType();

            if (!$returns instanceof ReflectionNamedType || $map !== $returns->getName()) {
                continue;
            }

            if (0 !== $method->getNumberOfParameters()) {
                continue;
            }

            $built = $method->invoke($repository);
            Assert::assertInstanceOf($map, $built);
            $maps[] = $built;
        }

        return $maps;
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function privateArray(object $holder, string $property): array
    {
        $value = (new ReflectionClass($holder))->getProperty($property)->getValue($holder);
        Assert::assertIsArray($value);

        return $value;
    }
}
