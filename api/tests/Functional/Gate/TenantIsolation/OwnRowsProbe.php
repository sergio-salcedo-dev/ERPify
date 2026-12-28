<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Gate\TenantIsolation;

use Erpify\Tests\Support\Dig;
use Erpify\Tests\Support\TenantRouteProbe;
use Generator;
use LogicException;
use PHPUnit\Framework\Assert;

/**
 * For a route with neither an id nor a collection, the assertion its line names.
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
        return match ($probe->subject) {
            'theOrganizationReadIsTheCallersOwn' => $this->foreignSentinels($route, 'organizationName'),
            'theAuditExportHoldsTheCallersRowsOnly' => $this->foreignSentinels($route, 'bank'),
            'theBankCountIsTheCallersOwn' => $this->foreignBanksCounted($route),
            'theBankTopicsAreTheCallersOwn', 'theBankAccountTopicsAreTheCallersOwn' => $this->sharedTopics($route),
            'anInvitationJoinsTheCallersOrganization' => $this->invitationsElsewhere($route),
            default => throw new LogicException(\sprintf('No assertion is called "%s".', $probe->subject)),
        };
    }

    /**
     * @param string $shown what the answer has to show of the caller's own
     *
     * @return Generator<int, string>
     */
    private function foreignSentinels(string $route, string $shown): Generator
    {
        $answer = $this->exchange->succeed($route, $this->exchange->ours());
        Assert::assertTrue(
            $answer->shows($this->exchange->ours()->value($shown)),
            \sprintf('%s does not show its caller their own %s.', $route, $shown),
        );

        foreach ($answer->carries($this->exchange->theirs()->sentinels()) as $leaked) {
            yield \sprintf("it shows the other organization's %s.", $leaked);
        }
    }

    /**
     * @return Generator<int, string>
     */
    private function foreignBanksCounted(string $route): Generator
    {
        $answer = $this->exchange->succeed($route, $this->exchange->ours());
        $total = Dig::int($answer->json(), 'total');
        Assert::assertGreaterThan(0, $total, 'The projection counted no bank, so its total compares nothing.');

        if (SeededOrganization::BANKS !== $total) {
            yield \sprintf('it counts %d banks for an organization that holds %d.', $total, SeededOrganization::BANKS);
        }
    }

    /**
     * @return Generator<int, string> each topic both organizations may subscribe to
     */
    private function sharedTopics(string $route): Generator
    {
        $topics = [];

        foreach ([$this->exchange->ours(), $this->exchange->theirs()] as $caller) {
            $answer = $this->exchange->succeed($route, $caller);
            Assert::assertSame(1, \preg_match('/"subscribe":\[(.*?)\]/', $answer->everything(), $claim));
            $granted = \json_decode(\sprintf('[%s]', $claim[1]), true, flags: JSON_THROW_ON_ERROR);
            Assert::assertIsArray($granted);
            Assert::assertNotSame([], $granted, $route . ' grants no topic, so there is nothing to compare.');
            $topics[] = \array_map(\json_encode(...), $granted);
        }

        foreach (\array_intersect(...$topics) as $topic) {
            yield 'both organizations may subscribe to ' . $topic;
        }
    }

    /**
     * Sent from each organization in turn: with one of them alone, a use case that picks whichever organization it
     * finds first would pass for the one it happens to find.
     *
     * @return Generator<int, string>
     */
    private function invitationsElsewhere(string $route): Generator
    {
        foreach ([$this->exchange->ours(), $this->exchange->theirs()] as $caller) {
            $email = \bin2hex(\random_bytes(6)) . '@erpify.test';
            $this->exchange->succeed($route, $caller, payload: ['email' => $email]);

            foreach (['membership' => 'user_id', 'iam_invitation' => 'invited_user_id'] as $table => $column) {
                $organization = $this->exchange->fetchOne(\sprintf(
                    'SELECT organization_id FROM %s WHERE %s = (SELECT id FROM identity_user WHERE email = :email)',
                    $table,
                    $column,
                ), ['email' => $email]);
                Assert::assertIsString($organization, \sprintf('The invitation wrote no %s.', $table));

                if ($organization !== $caller->id) {
                    yield \sprintf('its %s joins another organization than its sender.', $table);
                }
            }
        }
    }
}
