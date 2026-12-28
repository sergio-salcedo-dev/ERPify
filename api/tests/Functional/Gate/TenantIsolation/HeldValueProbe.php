<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Gate\TenantIsolation;

use Erpify\Tests\Support\TenantRouteProbe;
use Generator;
use PHPUnit\Framework\Assert;

/**
 * A value that is unique inside an organization may be taken in another one, and the answer does not say that it is
 * held elsewhere.
 *
 * @internal
 */
final readonly class HeldValueProbe
{
    /** An idempotency key is not refused when it is repeated: it answers with what it named the first time. */
    private const array REPLAYS = ['idempotencyKey' => 'upload', 'versionKey' => 'versionUpload'];

    private const array REFUSALS = [409, 422];

    public function __construct(private TenantExchange $exchange)
    {
    }

    /**
     * @return Generator<int, string> what the route gives away
     */
    public function violations(string $route, TenantRouteProbe $probe): Generator
    {
        $ours = $this->exchange->ours();
        $theirs = $this->exchange->theirs();
        $held = $theirs->value($probe->resource());
        $this->assertUniqueForItsOwner($route, $probe, $held);

        $fresh = $this->exchange->succeed($route, $ours);
        Assert::assertNotSame(
            [],
            \iterator_to_array($fresh->rows->to($ours), false),
            $route . ' writes nothing for a free value.',
        );
        $taken = $this->exchange->ask($route, $ours, $probe, $held);
        Assert::assertTrue(
            $taken->rows->hadRowOf($theirs->stored($probe->resource())),
            \sprintf('%s: no row held the %s to be compared.', $route, $probe->resource()),
        );

        $asFresh = $fresh->answer->shape($fresh->request);
        $asTaken = $taken->answer->shape($taken->request);

        if ($asTaken !== $asFresh) {
            yield \sprintf(
                "`%s` tells a value another organization holds from a free one:\n    held %s\n    free %s",
                $probe,
                \substr($asTaken, 0, 400),
                \substr($asFresh, 0, 400),
            );
        }

        foreach ([$fresh, $taken] as $sent) {
            foreach ($sent->answer->carries($theirs->hiddenFromOthers(), $held) as $leaked) {
                yield \sprintf("`%s` answers with the other organization's %s.", $probe, $leaked);
            }

            yield from $sent->rows->to($theirs, $ours, $held);

            yield from $sent->rows->misfiledBy($ours);
        }
    }

    private function assertUniqueForItsOwner(string $route, TenantRouteProbe $probe, string $held): void
    {
        $theirs = $this->exchange->theirs();
        $again = $this->exchange->ask($route, $theirs, $probe, $held)->answer;
        $first = self::REPLAYS[$probe->resource()] ?? null;

        Assert::assertTrue(
            null === $first
                ? \in_array($again->status, self::REFUSALS, true)
                : $again->succeeded() && $again->shows($theirs->value($first)),
            \sprintf(
                '%s does not refuse its owner a repeated %s, so nothing shows it is unique: %d %s',
                $route,
                $probe->subject,
                $again->status,
                \substr($again->body(), 0, 300),
            ),
        );
    }
}
