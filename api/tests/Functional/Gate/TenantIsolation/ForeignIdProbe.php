<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Gate\TenantIsolation;

use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Support\TenantRouteProbe;
use Generator;
use PHPUnit\Framework\Assert;

/**
 * Another organization's row, named in the path, the payload or the query, answers as a row that does not exist and
 * is left as it was.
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
        yield from $this->ownersControl($route, $probe);

        $noRow = TenantRouteRequests::absent($this->exchange->theirs()->value($probe->resource()));
        $absent = $this->exchange->ask($route, $this->exchange->ours(), $probe, $noRow)->answer;
        Assert::assertSame(
            TenantRouteProbe::FILTER === $probe->kind ? 200 : $probe->refusal,
            $absent->status,
            $route . ' about an id that does not exist.',
        );

        foreach ($probe->resources as $resource) {
            yield from $this->foreign($route, $probe, $resource, $absent->comparable($noRow));
        }
    }

    /**
     * The very request the other organization is about to send, by the one that owns what it names.
     *
     * @return Generator<int, string>
     */
    private function ownersControl(string $route, TenantRouteProbe $probe): Generator
    {
        $theirs = $this->exchange->theirs();
        $named = $theirs->value($probe->resource());
        $control = $this->exchange->succeed($route, $theirs, $probe);

        foreach ($control->answer->carries($this->exchange->ours()->hiddenFromOthers(), $named) as $leaked) {
            yield \sprintf("`%s` shows its own caller another organization's %s.", $probe, $leaked);
        }

        if (!$control->request->writes()) {
            $this->assertShowsOwnRow($route, $control->answer, $named);

            return;
        }

        Assert::assertNotSame(
            [],
            \iterator_to_array($control->rows->to($theirs), false),
            $route . ' changes nothing for its owner, so a foreign row left as it was proves nothing.',
        );

        yield from $control->rows->to($this->exchange->ours());

        yield from $control->rows->misfiledBy($theirs);

        // The request changed the row the other organization is about to name.
        $this->exchange->seed();
    }

    /**
     * @return Generator<int, string>
     */
    private function foreign(string $route, TenantRouteProbe $probe, string $resource, string $absent): Generator
    {
        $theirs = $this->exchange->theirs();
        $theirRow = $theirs->value($resource);
        $foreign = $this->exchange->ask($route, $this->exchange->ours(), $probe, $theirRow);
        Assert::assertTrue(
            $foreign->rows->hadRowOf($theirRow, $this->namedBy($probe, $theirRow)),
            \sprintf('%s: no row of %s was there to be compared.', $route, $resource),
        );

        if ($foreign->answer->comparable($theirRow) !== $absent) {
            yield \sprintf(
                "`%s` tells another organization's %s from no row:\n    theirs  %s\n    nobody's %s",
                $probe,
                $resource,
                \substr($foreign->answer->comparable($theirRow), 0, 400),
                \substr($absent, 0, 400),
            );
        }

        foreach ($foreign->answer->carries($theirs->hiddenFromOthers(), $theirRow) as $leaked) {
            yield \sprintf("`%s` answers with the other organization's %s.", $probe, $leaked);
        }

        yield from $foreign->rows->to($theirs);
    }

    /**
     * An id names its own row, and a row that refers to it is no substitute; a filter may name any column.
     */
    private function namedBy(TenantRouteProbe $probe, string $named): string
    {
        return TenantRouteProbe::FILTER !== $probe->kind && Uuid::isValid($named) ? 'id' : '\w+';
    }

    /**
     * An empty success would let the same emptiness pass for isolation.
     */
    private function assertShowsOwnRow(string $route, WireAnswer $answer, string $named): void
    {
        Assert::assertTrue(
            [] === $answer->json()
                ? '' !== $answer->body()
                : [] !== $answer->carries($this->exchange->theirs()->own(), $named),
            $route . ' answers its owner without showing anything of theirs.',
        );
    }
}
