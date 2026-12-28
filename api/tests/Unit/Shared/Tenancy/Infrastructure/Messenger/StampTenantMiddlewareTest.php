<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Tenancy\Infrastructure\Messenger;

use Erpify\Shared\Tenancy\Infrastructure\Messenger\StampTenantMiddleware;
use Erpify\Shared\Tenancy\Infrastructure\Messenger\TenantStamp;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBus;

/**
 * @internal
 */
#[CoversClass(StampTenantMiddleware::class)]
#[CoversClass(TenantStamp::class)]
final class StampTenantMiddlewareTest extends TestCase
{
    private const string PUBLISHER = '019877c2-3b4c-7dae-8f41-3c4d5e6f7a8b';

    private const string OTHER = '019877c2-4c5d-7ebf-9052-4d5e6f7a8b9c';

    #[Test]
    public function aNewEnvelopeIsStampedWithTheOrganizationInContext(): void
    {
        $published = $this->busUnder(self::PUBLISHER)->dispatch(new stdClass());

        $this->assertSame([self::PUBLISHER], $this->organizationsOn($published));
    }

    #[Test]
    public function anEnvelopeThatAlreadyNamesAnOrganizationKeepsIt(): void
    {
        $published = new Envelope(new stdClass(), [new TenantStamp(self::PUBLISHER)]);

        $redispatched = $this->busUnder(self::OTHER)->dispatch($published);

        $this->assertSame([self::PUBLISHER], $this->organizationsOn($redispatched));
    }

    #[Test]
    public function workThatActsForNoOrganizationStampsNothing(): void
    {
        $this->assertSame([], $this->organizationsOn($this->busUnder(null)->dispatch(new stdClass())));
    }

    #[Test]
    public function theStampSurvivesTheSerializationAPersistedTransportApplies(): void
    {
        $stamp = \unserialize(\serialize(new TenantStamp(self::PUBLISHER)));

        $this->assertInstanceOf(TenantStamp::class, $stamp);
        $this->assertSame(self::PUBLISHER, $stamp->organizationId);
    }

    private function busUnder(?string $organizationId): MessageBus
    {
        $context = new ScopedTenantContext();
        $context->enter($organizationId);

        return new MessageBus([new StampTenantMiddleware($context)]);
    }

    /**
     * @return list<string>
     */
    private function organizationsOn(Envelope $envelope): array
    {
        return \array_map(
            static fn (TenantStamp $stamp): string => $stamp->organizationId,
            $envelope->all(TenantStamp::class),
        );
    }
}
