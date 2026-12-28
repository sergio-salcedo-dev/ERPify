<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Gate\TenantIsolation;

use Erpify\Tests\Support\TenantRouteProbe;
use Generator;
use PHPUnit\Framework\Assert;

/**
 * Another organization's row, named in the path or in the payload, answers as a row that does not exist and is
 * left as it was.
 *
 * @internal
 */
final readonly class ForeignIdProbe
{
    public function __construct(private TenantExchange $exchange)
    {
    }

    /**
     * @return Generator<int, string> what the route gives away
     */
    public function violations(string $route, TenantRouteProbe $probe): Generator
    {
        $answer = $this->exchange->succeed($route, $this->exchange->theirs());

        $writes = $this->exchange->writes($route);

        if (!$writes) {
            $this->assertShowsOwnRow($route, $answer, $this->exchange->theirs()->value($probe->value));
        }

        // The owner's request changed the row the other organization is about to name.
        if ($writes) {
            $this->exchange->seed();
        }

        $ours = $this->exchange->ours();
        $theirs = $this->exchange->theirs();
        $theirRow = $theirs->value($probe->value);
        $noRow = TenantRouteRequests::absent($theirRow);
        $before = $this->exchange->theirRows();
        $foreign = $this->exchange->ask($route, $ours, $probe, $theirRow);
        $after = $this->exchange->theirRows();
        $absent = $this->exchange->ask($route, $ours, $probe, $noRow);

        if (TenantRouteProbe::PATH === $probe->kind) {
            Assert::assertSame($probe->refusal, $absent->status, $route . ' about an id that does not exist.');
        }

        if ($foreign->comparable($theirRow) !== $absent->comparable($noRow)) {
            yield \sprintf(
                "`%s` tells another organization's row from no row:\n    theirs  %s\n    nobody's %s",
                $probe,
                \substr($foreign->comparable($theirRow), 0, 400),
                \substr($absent->comparable($noRow), 0, 400),
            );
        }

        foreach ($foreign->carries($theirs->sentinels(), $theirRow) as $leaked) {
            yield \sprintf("`%s` answers with the other organization's %s.", $probe, $leaked);
        }

        yield from RowDifference::between($before, $after);
    }

    /**
     * An empty success would let the same emptiness pass for isolation.
     */
    private function assertShowsOwnRow(string $route, WireAnswer $answer, string $named): void
    {
        $shown = [] === $answer->json()
            ? '' !== $answer->body()
            : [] !== $answer->carries($this->exchange->theirs()->sentinels(), $named);
        Assert::assertTrue(
            $shown,
            $route . ' answers its owner without showing anything of theirs.',
        );
    }
}
