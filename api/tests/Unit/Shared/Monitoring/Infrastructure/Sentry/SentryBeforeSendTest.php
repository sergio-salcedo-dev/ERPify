<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Monitoring\Infrastructure\Sentry;

use Erpify\Shared\Correlation\Application\CorrelationContext;
use Erpify\Shared\ErrorContract\Domain\Exception\Conflict;
use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;
use Erpify\Shared\Monitoring\Infrastructure\Sentry\SentryBeforeSend;
use Erpify\Shared\Monitoring\Infrastructure\Sentry\SentryBeforeSendTransaction;
use Erpify\Shared\Monitoring\Infrastructure\Sentry\SentryEventFilter;
use Erpify\Shared\Monitoring\Infrastructure\Sentry\SentryEventScrubber;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Tests\Double\Correlation\FixedCorrelationContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sentry\Event;
use Sentry\EventHint;

/**
 * @internal
 */
#[CoversClass(SentryBeforeSend::class)]
final class SentryBeforeSendTest extends TestCase
{
    public function testDropsClientErrorWithoutScrubbing(): void
    {
        $hint = EventHint::fromArray([
            'exception' => new class ('conflict', 'in use') extends DomainException implements Conflict {
            },
        ]);

        $event = Event::createEvent();
        $event->setRequest(['url' => 'https://erpify.test/api/v1/banks/1', 'method' => 'DELETE']);

        $this->assertNotInstanceOf(Event::class, $this->beforeSend()($event, $hint));
    }

    public function testKeepsAndScrubsNonClientErrorEvent(): void
    {
        $event = Event::createEvent();
        $event->setExtra(['token' => 'top-secret', 'safe' => 'keep']);

        $hint = EventHint::fromArray(['exception' => new RuntimeException('boom')]);

        $result = $this->beforeSend()($event, $hint);

        $this->assertSame($event, $result);
        $this->assertSame(['safe' => 'keep'], $event->getExtra(), 'Kept events are still PII-scrubbed.');
    }

    public function testTagsAKeptEventWithTheCorrelationIdOfTheUnitOfWorkThatRaisedIt(): void
    {
        $event = Event::createEvent();

        $this->beforeSend()($event, EventHint::fromArray(['exception' => new RuntimeException('boom')]));

        $this->assertSame(['correlation_id' => FixedCorrelationContext::ID], $event->getTags());
    }

    public function testAnEventThatAlreadyCarriesTheTagLeavesWithTheCurrentId(): void
    {
        $event = Event::createEvent();
        $event->setTag('correlation_id', 'set-by-something-else');

        $this->beforeSend()($event, EventHint::fromArray(['exception' => new RuntimeException('boom')]));

        $this->assertSame(FixedCorrelationContext::ID, $event->getTags()['correlation_id'] ?? null);
    }

    public function testADroppedEventNeverAsksForTheCorrelationId(): void
    {
        $hint = EventHint::fromArray([
            'exception' => new class ('conflict', 'in use') extends DomainException implements Conflict {
            },
        ]);
        $correlation = $this->createMock(CorrelationContext::class);
        $correlation->expects($this->never())->method('current');

        $beforeSend = new SentryBeforeSend(
            new SentryEventFilter(),
            new SentryEventScrubber(),
            $correlation,
            new ScopedTenantContext(),
        );

        $event = Event::createEvent();
        $event->setRequest(['url' => 'https://erpify.test/api/v1/banks/1', 'method' => 'DELETE']);

        $this->assertNotInstanceOf(Event::class, $beforeSend($event, $hint));
    }

    public function testAnEventLeavesTaggedWithTheOrganizationItsWorkActsFor(): void
    {
        $tenant = new ScopedTenantContext();
        $tenant->enter('019877c2-3b4c-7dae-8f41-3c4d5e6f7a8b');
        $hint = EventHint::fromArray(['exception' => new RuntimeException('boom')]);

        $kept = $this->beforeSend($tenant)(Event::createEvent(), $hint);
        $this->assertSame('019877c2-3b4c-7dae-8f41-3c4d5e6f7a8b', $kept?->getTags()['organization_id'] ?? null);

        $transaction = (new SentryBeforeSendTransaction(
            new SentryEventScrubber(),
            new FixedCorrelationContext(),
            $tenant,
        ))(Event::createTransaction());
        $this->assertSame('019877c2-3b4c-7dae-8f41-3c4d5e6f7a8b', $transaction->getTags()['organization_id'] ?? null);
    }

    public function testAnEventOfWorkThatActsForNoOrganizationCarriesNoSuchTag(): void
    {
        $hint = EventHint::fromArray(['exception' => new RuntimeException('boom')]);

        $kept = $this->beforeSend()(Event::createEvent(), $hint);

        $this->assertInstanceOf(Event::class, $kept);
        $this->assertArrayNotHasKey('organization_id', $kept->getTags());
    }

    private function beforeSend(ScopedTenantContext $tenant = new ScopedTenantContext()): SentryBeforeSend
    {
        return new SentryBeforeSend(
            new SentryEventFilter(),
            new SentryEventScrubber(),
            new FixedCorrelationContext(),
            $tenant,
        );
    }
}
