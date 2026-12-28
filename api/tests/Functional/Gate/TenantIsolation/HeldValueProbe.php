<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Gate\TenantIsolation;

use Erpify\Tests\Support\TenantRouteProbe;
use Generator;
use PHPUnit\Framework\Assert;

/**
 * A value that is unique inside an organization may be taken in another one.
 *
 * @internal
 */
final readonly class HeldValueProbe
{
    public function __construct(private TenantExchange $exchange)
    {
    }

    /**
     * @return Generator<int, string> what the route gives away
     */
    public function violations(string $route, TenantRouteProbe $probe): Generator
    {
        $held = $this->exchange->theirs()->value($probe->value);
        $again = $this->exchange->ask($route, $this->exchange->theirs(), $probe, $held);
        Assert::assertTrue(
            $again->status >= 400 || [] !== $again->carries($this->exchange->theirs()->sentinels(), $held),
            \sprintf('%s does not refuse a repeated %s, so nothing shows it is unique.', $route, $probe->subject),
        );

        $fresh = $this->exchange->succeed($route, $this->exchange->ours());

        $before = $this->exchange->theirRows();
        $taken = $this->exchange->ask($route, $this->exchange->ours(), $probe, $held);

        if ($taken->status !== $fresh->status) {
            yield \sprintf(
                '`%s` answers %d where a free value answers %d: %s',
                $probe,
                $taken->status,
                $fresh->status,
                \substr($taken->body(), 0, 300),
            );
        }

        foreach ($taken->carries($this->exchange->theirs()->sentinels(), $held) as $leaked) {
            yield \sprintf("`%s` answers with the other organization's %s.", $probe, $leaked);
        }

        yield from RowDifference::between($before, $this->exchange->theirRows(), $held);
    }
}
