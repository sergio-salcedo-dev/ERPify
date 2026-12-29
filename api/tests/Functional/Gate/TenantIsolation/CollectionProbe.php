<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Gate\TenantIsolation;

use Erpify\Tests\Support\Dig;
use Erpify\Tests\Support\TenantRouteProbe;
use Generator;
use PHPUnit\Framework\Assert;

/**
 * A list, walked by each organization: every page of every sort, in both directions between the two of them. Three
 * things are judged apart, because three things have to be scoped: the rows, how many there are said to be, and the
 * cursor. One instance judges one route over one seed, and walks it once.
 *
 * @internal
 */
final class CollectionProbe
{
    /**
     * As few rows a page as can be, so nearly every row is reached through a cursor. Two when the oldest come first:
     * a read of the audit trail adds a row to it, and one row a page would never catch up with its end.
     */
    private const array ROWS_A_PAGE = ['DESC' => '1', 'ASC' => '2'];

    private const int LONGEST_WALK = 200;

    /** @var array<string, non-empty-list<WireAnswer>> by organization and query */
    private array $walked = [];

    private ?TenantRouteProbe $rows = null;

    public function __construct(private readonly TenantExchange $exchange)
    {
    }

    /**
     * @return Generator<int, string> what the route gives away
     */
    public function violations(string $route, TenantRouteProbe $probe): Generator
    {
        if (TenantRouteProbe::COLLECTION === $probe->kind) {
            $this->rows = $probe;
        }

        foreach ($this->exchange->bothWays() as $turn => [$caller, $other]) {
            foreach ($this->rows->sorts ?? [] as $index => $sort) {
                $direction = 0 === ($turn + $index) % 2 ? 'DESC' : 'ASC';
                $query = [
                    'sort' => $sort,
                    'direction' => $direction,
                    'limit' => self::ROWS_A_PAGE[$direction],
                    'paginationMode' => 'detailed',
                ];
                $pages = $this->walked[$caller->id . $sort] ??= $this->walk($route, $caller, $query);

                yield from match ($probe->kind) {
                    TenantRouteProbe::COUNT => $this->miscounted($route, $sort, $pages, $caller),
                    TenantRouteProbe::CURSOR => $this->reused(
                        $route,
                        $sort,
                        ['limit' => '1'] + $query,
                        $caller,
                        $other,
                    ),
                    default => $this->foreignRows($route, $probe, $sort, $pages, $caller, $other),
                };
            }

            if (TenantRouteProbe::COLLECTION === $probe->kind) {
                yield from $this->otherReads($route, $probe, $caller, $other);
            }
        }
    }

    /**
     * @param non-empty-list<WireAnswer> $pages
     *
     * @return Generator<int, string>
     */
    private function foreignRows(
        string $route,
        TenantRouteProbe $probe,
        string $sort,
        array $pages,
        SeededOrganization $caller,
        SeededOrganization $other,
    ): Generator {
        foreach ($probe->resources as $resource) {
            Assert::assertTrue(
                \array_any($pages, fn (WireAnswer $page): bool => $this->lists($page, $caller->value($resource))),
                \sprintf('%s by %s does not show its caller their own %s.', $route, $sort, $resource),
            );
        }

        Assert::assertSame(
            $this->exchange->hasClause($route, TenantRouteProbe::COUNT),
            null !== $this->stated($pages[0]),
            $route . ' owes a `count` clause exactly when it states how many rows there are.',
        );

        foreach ($pages as $page) {
            yield from $this->leaks('by ' . $sort, $page, $other);
        }
    }

    /**
     * The page before the last one, through its own link, and the list under a filter that both organizations' rows
     * satisfy.
     *
     * @return Generator<int, string>
     */
    private function otherReads(
        string $route,
        TenantRouteProbe $probe,
        SeededOrganization $caller,
        SeededOrganization $other,
    ): Generator {
        $pages = \array_find(
            \array_map(fn (string $sort): array => $this->walked[$caller->id . $sort] ?? [], $probe->sorts),
            static fn (array $walk): bool => \count($walk) > 1,
        );
        Assert::assertNotNull($pages, $route . ' has a single page under every sort.');
        $back = $this->linked($pages[\count($pages) - 1], 'prev');
        Assert::assertNotNull($back, $route . ' hands out no way back from its last page.');
        $previous = $this->exchange->succeed($route, $caller, query: $back)->answer;
        Assert::assertNotSame([], $this->items($previous), $route . ' shows nothing on the way back.');

        yield from $this->leaks('on the way back', $previous, $other);

        $filter = TenantRouteRequests::filterOf($route);

        if ([] !== $filter) {
            $filtered = $this->exchange->succeed($route, $caller, query: $filter)->answer;
            Assert::assertTrue(
                $this->lists($filtered, $caller->value($probe->resource())),
                \sprintf('%s does not show its caller their own %s under a filter.', $route, $probe->resource()),
            );

            yield from $this->leaks('under a filter', $filtered, $other);
        }
    }

    /**
     * @return Generator<int, string>
     */
    private function leaks(string $where, WireAnswer $page, SeededOrganization $other): Generator
    {
        foreach ($page->carries($other->hiddenFromOthers()) as $leaked) {
            yield \sprintf("%s it shows the other organization's %s.", $where, $leaked);
        }
    }

    /**
     * Against the caller's own rows and not against those shown, which an unscoped list counts right.
     *
     * @param non-empty-list<WireAnswer> $pages
     *
     * @return Generator<int, string>
     */
    private function miscounted(string $route, string $sort, array $pages, SeededOrganization $caller): Generator
    {
        $own = 0;

        foreach ($pages as $page) {
            foreach ($this->items($page) as $item) {
                $own += $caller->lists(self::text($item)) ? 1 : 0;
            }
        }

        foreach ($pages as $page) {
            $stated = $this->stated($page);
            Assert::assertNotNull($stated, $route . ' stopped stating how many rows there are.');

            if ($stated !== $own) {
                yield \sprintf('by %s it counts %d rows for an organization that has %d.', $sort, $stated, $own);

                return;
            }
        }
    }

    /**
     * @param array<string, string> $query
     *
     * @return Generator<int, string>
     */
    private function reused(
        string $route,
        string $sort,
        array $query,
        SeededOrganization $caller,
        SeededOrganization $other,
    ): Generator {
        $next = $this->linked($this->exchange->succeed($route, $caller, query: $query)->answer, 'next');
        Assert::assertNotNull($next, $route . ' has a single row, so it hands out no cursor to try.');
        // The query alone has to be good for them, or it would not be the cursor that was refused.
        $this->exchange->succeed($route, $other, query: $query);
        $reused = $this->exchange->ask($route, $other, query: [...$query, 'after' => $next['after'] ?? ''])->answer;

        if (!$reused->isInvalidCursor()) {
            yield \sprintf(
                'by %s its cursor, sent by another organization, answers %d and not that it is invalid.',
                $sort,
                $reused->status,
            );
        }
    }

    /**
     * @param array<string, string> $query
     *
     * @return non-empty-list<WireAnswer>
     */
    private function walk(string $route, SeededOrganization $caller, array $query): array
    {
        $pages = [];
        $next = $query;

        do {
            $page = $this->exchange->succeed($route, $caller, query: $next)->answer;
            $pages[] = $page;
            $next = $this->linked($page, 'next');
        } while (null !== $next && \count($pages) < self::LONGEST_WALK);

        Assert::assertNull($next, $route . ' never reaches a last page.');

        return $pages;
    }

    /**
     * @return array<string, string>|null the query of a link of the page
     */
    private function linked(WireAnswer $page, string $relation): ?array
    {
        $link = Dig::value($page->json(), 'pagination', 'links', $relation);

        if (!\is_string($link)) {
            return null;
        }

        \parse_str((string) \parse_url($link, PHP_URL_QUERY), $query);
        $named = [];

        foreach ($query as $name => $value) {
            $named[(string) $name] = \is_string($value) ? $value : '';
        }

        return $named;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function items(WireAnswer $page): array
    {
        return Dig::array($page->json()['data'] ?? null);
    }

    /**
     * As one of its rows: its cursor names a row that the page may not show.
     */
    private function lists(WireAnswer $page, string $value): bool
    {
        return false !== \stripos(self::text($this->items($page)), $value);
    }

    private static function text(mixed $rows): string
    {
        return \json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    private function stated(WireAnswer $page): ?int
    {
        $count = Dig::value($page->json(), 'pagination', 'count');

        return \is_int($count) ? $count : null;
    }
}
