<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Tenancy\Infrastructure\Messenger;

use Closure;
use Erpify\Shared\Tenancy\Infrastructure\Messenger\RefuseTenantlessDeliveryMiddleware;
use Erpify\Shared\Tenancy\Infrastructure\Messenger\TenantBound;
use Erpify\Shared\Tenancy\Infrastructure\Messenger\TenantlessRefusal;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Tests\Functional\Shared\Tenancy\Fixtures\TenantBoundProbeHandler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * @internal
 */
#[CoversClass(RefuseTenantlessDeliveryMiddleware::class)]
#[CoversClass(TenantlessRefusal::class)]
#[CoversClass(TenantBound::class)]
final class RefuseTenantlessDeliveryMiddlewareTest extends TestCase
{
    private const string ORGANIZATION = '019877c2-3b4c-7dae-8f41-3c4d5e6f7a8b';

    private TenantBoundProbeHandler $tenantBound;

    private int $platformCalls = 0;

    protected function setUp(): void
    {
        $this->tenantBound = new TenantBoundProbeHandler();
    }

    #[Test]
    public function aDeliveryThatNamesNoOrganizationReachesNoHandlerWhenOneOfThemIsTenantBound(): void
    {
        $bus = $this->bus(null, [$this->platformHandler(), $this->tenantBound]);

        try {
            $bus->dispatch($this->delivered());
            $this->fail('the delivery was handled');
        } catch (UnrecoverableMessageHandlingException) {
            $this->assertSame(0, $this->tenantBound->calls);
            $this->assertSame(0, $this->platformCalls, 'a handler ran for a message that then dead-lettered');
        }
    }

    #[Test]
    public function aDeliveryThatNamesOneIsHandled(): void
    {
        $this->bus(self::ORGANIZATION, [$this->tenantBound])->dispatch($this->delivered());

        $this->assertSame(1, $this->tenantBound->calls);
    }

    #[Test]
    public function aPlatformHandlerNeedsNone(): void
    {
        $this->bus(null, [$this->platformHandler()])->dispatch($this->delivered());

        $this->assertSame(1, $this->platformCalls);
    }

    #[Test]
    public function aMessageHandledInProcessIsNotADelivery(): void
    {
        $this->bus(null, [$this->tenantBound])->dispatch(new stdClass());

        $this->assertSame(1, $this->tenantBound->calls);
    }

    private function delivered(): Envelope
    {
        return new Envelope(new stdClass(), [new ReceivedStamp('async')]);
    }

    private function platformHandler(): Closure
    {
        return function (): void {
            ++$this->platformCalls;
        };
    }

    /**
     * @param list<callable> $handlers
     */
    private function bus(?string $organizationId, array $handlers): MessageBus
    {
        $context = new ScopedTenantContext();
        $context->enter($organizationId);
        $locator = new HandlersLocator([stdClass::class => $handlers]);

        return new MessageBus([
            new RefuseTenantlessDeliveryMiddleware($context, $locator),
            new HandleMessageMiddleware($locator),
        ]);
    }
}
