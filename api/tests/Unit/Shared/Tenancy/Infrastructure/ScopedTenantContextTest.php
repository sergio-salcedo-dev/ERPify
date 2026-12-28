<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Tenancy\Infrastructure;

use Erpify\Shared\Tenancy\Application\TenantNotInContext;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(ScopedTenantContext::class)]
#[CoversClass(TenantNotInContext::class)]
final class ScopedTenantContextTest extends TestCase
{
    private const string ORGANIZATION = '019877c2-3b4c-7dae-8f41-3c4d5e6f7a8b';

    #[Test]
    public function itAnswersTheOrganizationOfTheUnitOfWorkInFlight(): void
    {
        $context = new ScopedTenantContext();
        $context->enter(self::ORGANIZATION);

        $this->assertSame(self::ORGANIZATION, $context->organizationId());
        $this->assertSame(self::ORGANIZATION, $context->organizationIdIfAny());
    }

    #[Test]
    public function aReadWithNoOrganizationThrowsRatherThanAnsweringNothing(): void
    {
        $context = new ScopedTenantContext();
        $this->assertNull($context->organizationIdIfAny());

        $this->expectException(TenantNotInContext::class);

        $context->organizationId();
    }

    #[Test]
    public function workThatActsForNoOrganizationDoesNotInheritThePreviousOne(): void
    {
        $context = new ScopedTenantContext();
        $context->enter(self::ORGANIZATION);
        $context->enter(null);

        $this->expectException(TenantNotInContext::class);

        $context->organizationId();
    }

    #[Test]
    public function leavingAndTheServiceResetBothForgetIt(): void
    {
        $context = new ScopedTenantContext();

        $context->enter(self::ORGANIZATION);
        $context->leave();
        $this->assertNull($context->organizationIdIfAny());

        $context->enter(self::ORGANIZATION);
        $context->reset();
        $this->assertNull($context->organizationIdIfAny());
    }
}
