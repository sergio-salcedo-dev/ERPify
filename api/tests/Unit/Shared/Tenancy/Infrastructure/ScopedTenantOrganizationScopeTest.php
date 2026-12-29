<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Tenancy\Infrastructure;

use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantOrganizationScope;
use Erpify\Shared\Uuid\Domain\InvalidUuidException;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @internal
 */
#[CoversClass(ScopedTenantOrganizationScope::class)]
final class ScopedTenantOrganizationScopeTest extends TestCase
{
    private const string FIRST = '019877c2-3b4c-7dae-8f41-3c4d5e6f7a8b';

    private const string SECOND = '019877c2-3b4c-7dae-8f41-3c4d5e6f7a8c';

    private ScopedTenantContext $context;

    private ScopedTenantOrganizationScope $scope;

    #[Override]
    protected function setUp(): void
    {
        $this->context = new ScopedTenantContext();
        $this->scope = new ScopedTenantOrganizationScope($this->context);
    }

    #[Test]
    public function theWorkActsForTheOrganizationNamedAndTheOneInContextComesBack(): void
    {
        $this->context->enter(self::FIRST);

        $this->assertSame(self::SECOND, $this->scope->within(self::SECOND, $this->context->organizationId(...)));
        $this->assertSame(self::FIRST, $this->context->organizationId());
    }

    #[Test]
    public function workThatActedForNobodyActsForNobodyAfterwards(): void
    {
        $this->assertSame(self::FIRST, $this->scope->within(self::FIRST, $this->context->organizationId(...)));
        $this->assertNull($this->context->organizationIdIfAny());
    }

    #[Test]
    public function aFailureOfTheWorkLeavesAndRestoresWhoWasInContext(): void
    {
        $this->context->enter(self::FIRST);
        $failure = new RuntimeException('the work failed');
        $reached = null;

        try {
            $this->scope->within(self::SECOND, static fn (): never => throw $failure);
        } catch (RuntimeException $runtimeException) {
            $reached = $runtimeException;
        }

        $this->assertSame($failure, $reached);
        $this->assertSame(self::FIRST, $this->context->organizationId());
    }

    #[Test]
    public function oneInsideAnotherReturnsToTheOuterOne(): void
    {
        $seen = $this->scope->within(self::FIRST, fn (): array => [
            $this->scope->within(self::SECOND, $this->context->organizationId(...)),
            $this->context->organizationId(),
        ]);

        $this->assertSame([self::SECOND, self::FIRST], $seen);
    }

    #[Test]
    public function anIdThatIsNoUuidIsRefusedBeforeTheWorkRuns(): void
    {
        $this->context->enter(self::FIRST);
        $ran = false;

        try {
            $this->scope->within('', static function () use (&$ran): void {
                $ran = true;
            });
            $this->fail('A malformed organization was accepted.');
        } catch (InvalidUuidException) {
            $this->assertFalse($ran);
            $this->assertSame(self::FIRST, $this->context->organizationId());
        }
    }
}
