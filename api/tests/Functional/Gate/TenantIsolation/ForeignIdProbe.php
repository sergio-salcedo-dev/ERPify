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

        // A parameter of the query is a place in a list, which gives nothing away to whoever has no row after it.
        $turns = TenantRouteProbe::QUERY === $probe->kind
            ? $this->exchange->bothWays()
            : [[$this->exchange->ours(), $this->exchange->theirs()]];

        foreach ($turns as [$caller, $other]) {
            yield from $this->asked($route, $probe, $caller, $other);
        }
    }

    /**
     * @return Generator<int, string>
     */
    private function asked(
        string $route,
        TenantRouteProbe $probe,
        SeededOrganization $caller,
        SeededOrganization $other,
    ): Generator {
        $noRow = TenantRouteRequests::absent($other->value($probe->resource()));
        $absent = $this->exchange->ask($route, $caller, $probe, $noRow)->answer;
        Assert::assertSame(
            TenantRouteProbe::FILTER === $probe->kind ? 200 : $probe->refusal,
            $absent->status,
            $route . ' about an id that does not exist.',
        );

        foreach ($probe->resources as $resource) {
            $foreign = $this->exchange->ask($route, $caller, $probe, $other->value($resource));

            yield from $this->foreign($route, $probe, $resource, $other, $foreign, $absent->comparable($noRow));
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

        yield from $control->rows->misfiledBy(
            $theirs,
            $probe->unowned,
            TwoOrganizations::ELSEWHERE === $probe->resource() ? $theirs->value('elsewhere') : null,
        );

        // The request changed the row the other organization is about to name.
        $this->exchange->seed();
    }

    /**
     * @return Generator<int, string>
     */
    private function foreign(
        string $route,
        TenantRouteProbe $probe,
        string $resource,
        SeededOrganization $theirs,
        Exchanged $foreign,
        string $absent,
    ): Generator {
        $theirRow = $theirs->value($resource);
        Assert::assertTrue(
            $foreign->rows->hadRowOf($theirRow, $this->namedBy($probe, $resource, $theirRow)),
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
     * An id names its own row, and a row that refers to it is no substitute; a filter may name any column. Somebody
     * invited is the exception: their invitation is all there is, and it names them under a column of its own.
     */
    private function namedBy(TenantRouteProbe $probe, string $resource, string $named): string
    {
        if (TenantRouteProbe::FILTER === $probe->kind || !Uuid::isValid($named)) {
            return '\w+';
        }

        return TwoOrganizations::INVITEE === $resource ? 'invited_user_id' : 'id';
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
