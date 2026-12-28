<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Gate\TenantIsolation;

use Erpify\Tests\Support\Dig;
use Erpify\Tests\Support\TenantRouteProbe;
use Generator;
use PHPUnit\Framework\Assert;

/**
 * Every page of every sort shows the caller all of their own rows and none of anybody else's, its count is the rows
 * it shows, and the cursor it hands out is of no use to another organization.
 *
 * @internal
 */
final readonly class CollectionProbe
{
    /** One row a page, so every row but the first is reached through a cursor. */
    private const array WALK = ['limit' => '1', 'paginationMode' => 'detailed', 'direction' => 'DESC'];

    private const int LONGEST_WALK = 200;

    public function __construct(private TenantExchange $exchange)
    {
    }

    /**
     * @return Generator<int, string> what the route gives away
     */
    public function violations(string $route, TenantRouteProbe $probe): Generator
    {
        foreach ($probe->sorts as $sort) {
            $query = ['sort' => $sort, ...self::WALK];
            $pages = $this->walk($route, $query);

            foreach ($probe->shows as $resource) {
                Assert::assertNotSame([], \array_filter(
                    $pages,
                    fn (WireAnswer $page): bool => $page->shows($this->exchange->ours()->value($resource)),
                ), \sprintf('%s by %s does not show its caller their own %s.', $route, $sort, $resource));
            }

            foreach ($pages as $page) {
                foreach ($page->carries($this->exchange->theirs()->sentinels()) as $leaked) {
                    yield \sprintf("by %s it shows the other organization's %s.", $sort, $leaked);
                }
            }

            // Null from a route that never states how many rows there are.
            $count = Dig::value($pages[0]->json(), 'pagination', 'count');

            if (\is_int($count) && \count($pages) !== $count) {
                yield \sprintf('by %s it counts %d rows and shows %d.', $sort, $count, \count($pages));
            }

            $cursor = $this->cursorAfter($pages[0]);
            Assert::assertNotNull($cursor, $route . ' has a single row, so it hands out no cursor to try.');
            $reused = $this->exchange->ask(
                $route,
                $this->exchange->theirs(),
                query: [...$query, 'after' => $cursor],
            );

            if ($reused->status < 400) {
                yield \sprintf('by %s its cursor is accepted from another organization.', $sort);
            }
        }
    }

    /**
     * @param array<string, string> $query
     *
     * @return non-empty-list<WireAnswer>
     */
    private function walk(string $route, array $query): array
    {
        $pages = [];
        $cursor = null;

        do {
            $page = $this->exchange->succeed($route, $this->exchange->ours(), [
                ...$query,
                ...null === $cursor ? [] : ['after' => $cursor],
            ]);
            $pages[] = $page;
            $cursor = $this->cursorAfter($page);
        } while (null !== $cursor && \count($pages) < self::LONGEST_WALK);

        Assert::assertNull($cursor, $route . ' never reaches a last page.');

        return $pages;
    }

    private function cursorAfter(WireAnswer $page): ?string
    {
        $next = Dig::value($page->json(), 'pagination', 'links', 'next');

        if (!\is_string($next)) {
            return null;
        }

        \parse_str((string) \parse_url($next, PHP_URL_QUERY), $query);

        return Dig::string($query, 'after');
    }
}
