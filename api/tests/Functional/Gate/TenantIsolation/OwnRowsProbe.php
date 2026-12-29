<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Gate\TenantIsolation;

use Erpify\Tests\Support\Dig;
use Erpify\Tests\Support\TenantRouteProbe;
use Generator;
use LogicException;
use PHPUnit\Framework\Assert;

/**
 * For a route with neither an id nor a collection, the assertion its line names. Each is asked by both organizations
 * in turn: with one of them alone, a use case that picks whichever organization it finds first would pass for the
 * one it happens to find.
 *
 * @internal
 */
final readonly class OwnRowsProbe
{
    public function __construct(private TenantExchange $exchange)
    {
    }

    /**
     * @return Generator<int, string> what the route gives away
     */
    public function violations(string $route, TenantRouteProbe $probe): Generator
    {
        foreach ($this->exchange->bothWays() as [$caller, $other]) {
            yield from match ($probe->subject) {
                'theOrganizationReadIsTheCallersOwn' => $this->shown($route, 'organizationName', $caller, $other),
                'theAuditExportHoldsTheCallersRowsOnly' => $this->shown($route, 'bank', $caller, $other),
                'theBankCountIsTheCallersOwn' => $this->banksCounted($route, $caller),
                'theBankTopicsAreTheCallersOwn',
                'theBankAccountTopicsAreTheCallersOwn' => $this->topics($route, $caller, $other),
                'anInvitationJoinsTheCallersOrganization' => $this->invited($route, $caller, $other),
                'anInvitationOfAPersonKnownElsewhereCanBeAccepted' => $this->accepted($route, $caller, $other),
                'anInvitationOfAPersonKnownElsewhereIsListed' => $this->listed($route, $caller, $other),
                default => throw new LogicException(\sprintf('No assertion is called "%s".', $probe->subject)),
            };
        }
    }

    /**
     * @param string $shown what the answer has to show of the caller's own
     *
     * @return Generator<int, string>
     */
    private function shown(
        string $route,
        string $shown,
        SeededOrganization $caller,
        SeededOrganization $other,
    ): Generator {
        $answer = $this->exchange->succeed($route, $caller)->answer;

        Assert::assertTrue(
            $answer->shows($caller->value($shown)),
            \sprintf('%s does not show its caller their own %s.', $route, $shown),
        );

        foreach ($answer->carries($other->hiddenFromOthers()) as $leaked) {
            yield \sprintf("it shows the other organization's %s.", $leaked);
        }
    }

    /**
     * @return Generator<int, string>
     */
    private function banksCounted(string $route, SeededOrganization $caller): Generator
    {
        $total = Dig::int($this->exchange->succeed($route, $caller)->answer->json(), 'total');

        if ($caller->banks !== $total) {
            yield \sprintf('it counts %d banks for an organization that holds %d.', $total, $caller->banks);
        }
    }

    /**
     * @return Generator<int, string> what the caller may subscribe to and should not, or should and may not
     */
    private function topics(string $route, SeededOrganization $caller, SeededOrganization $other): Generator
    {
        $granted = $this->granted($route, $caller);

        foreach (\array_intersect($granted, $this->granted($route, $other)) as $topic) {
            yield 'both organizations may subscribe to ' . $topic;
        }

        if ($granted !== $this->granted($route, $caller->askedBy('colleague'))) {
            yield 'two administrators of one organization may not subscribe to the same topics.';
        }

        $answer = $this->exchange->succeed($route, $caller)->answer;

        foreach ($answer->carries($other->hiddenFromOthers()) as $leaked) {
            yield \sprintf("it grants a topic of the other organization's %s.", $leaked);
        }
    }

    /**
     * @return non-empty-list<string>
     */
    private function granted(string $route, SeededOrganization $caller): array
    {
        $answer = $this->exchange->succeed($route, $caller)->answer;
        Assert::assertSame(1, \preg_match('/"subscribe":\[(.*?)\]/', $answer->everything(), $claim));
        $topics = [];

        foreach (Dig::array(\json_decode(\sprintf('[%s]', $claim[1]), true, flags: JSON_THROW_ON_ERROR)) as $topic) {
            $topics[] = \json_encode($topic, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        }

        Assert::assertNotSame([], $topics, $route . ' grants no topic, so there is nothing to compare.');

        return $topics;
    }

    /**
     * @return Generator<int, string>
     */
    private function invited(string $route, SeededOrganization $caller, SeededOrganization $other): Generator
    {
        $sent = $this->exchange->succeed($route, $caller);

        Assert::assertTrue($sent->rows->wroteTo('iam_invitation'), 'The invitation wrote no iam_invitation.');
        Assert::assertFalse($sent->rows->wroteTo('membership'), 'Somebody joined because they were invited.');

        yield from $sent->rows->misfiledBy($caller);

        yield from $sent->rows->to($other);
    }

    /**
     * @return Generator<int, string>
     */
    private function accepted(string $route, SeededOrganization $caller, SeededOrganization $other): Generator
    {
        $this->invite($route, $caller, $other);

        if (!$this->exchange->acceptsTheLastInvitationMailed()) {
            yield 'the link it mailed somebody another organization knows is refused as a dead one.';
        }
    }

    /**
     * @return Generator<int, string>
     */
    private function listed(string $route, SeededOrganization $caller, SeededOrganization $other): Generator
    {
        $this->invite($route, $caller, $other);
        $list = $this->exchange->succeed('backoffice_user_search', $caller, query: ['limit' => '100'])->answer;

        if (!$list->shows($other->value('memberEmail'))) {
            yield 'the list of its own people does not show whom it invited, when another organization knows them.';
        }
    }

    private function invite(string $route, SeededOrganization $caller, SeededOrganization $other): void
    {
        $sent = $this->exchange->ask(
            $route,
            $caller,
            TenantRouteProbe::parse('accepts email=memberEmail'),
            $other->value('memberEmail'),
        );

        Assert::assertTrue($sent->answer->succeeded(), $sent->answer->body());
    }
}
