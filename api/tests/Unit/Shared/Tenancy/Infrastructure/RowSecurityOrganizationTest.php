<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Tenancy\Infrastructure;

use Erpify\Shared\Tenancy\Infrastructure\Dbal\RowSecurityOrganization;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantOrganizationScope;
use Erpify\Shared\Uuid\Domain\InvalidUuidException;
use LogicException;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @internal
 */
#[CoversClass(RowSecurityOrganization::class)]
#[UsesClass(ScopedTenantContext::class)]
#[UsesClass(ScopedTenantOrganizationScope::class)]
final class RowSecurityOrganizationTest extends TestCase
{
    private const string FIRST = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4b01';

    private const string SECOND = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4b02';

    private const string PERSON = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4b03';

    private ScopedTenantContext $context;

    private ScopedTenantOrganizationScope $scope;

    private RowSecurityOrganization $rows;

    #[Override]
    protected function setUp(): void
    {
        $this->context = new ScopedTenantContext();
        $this->scope = new ScopedTenantOrganizationScope($this->context);
        $this->rows = new RowSecurityOrganization($this->context);
    }

    #[Test]
    public function workForANamedOrganizationInsideTheScopeOfAnotherIsLegal(): void
    {
        $seen = $this->scope->within(self::FIRST, fn (): array => [
            $this->rows->current(),
            $this->rows->actingFor(self::SECOND, $this->rows->current(...)),
            $this->rows->current(),
        ]);

        $this->assertSame([self::FIRST, self::SECOND, self::FIRST], $seen);
    }

    #[Test]
    public function aScopeOpenedInsideWorkForANamedOrganizationIsRefused(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains(
            'Another organization was put in context inside work for a named one.',
        );

        $this->rows->actingFor(self::SECOND, fn (): string => $this->scope->within(
            self::FIRST,
            $this->rows->current(...),
        ));
    }

    /** The scope of the very organization the work names is refused too: what moved is what the predicates read. */
    #[Test]
    public function aRefusalLeavesNothingBehind(): void
    {
        $this->context->enter(self::FIRST);

        try {
            $this->rows->actingFor(self::SECOND, fn (): string => $this->scope->within(
                self::SECOND,
                $this->rows->current(...),
            ));
            $this->fail('the scope was not refused');
        } catch (LogicException) {
            $this->assertSame(self::FIRST, $this->rows->current());
        }
    }

    #[Test]
    public function nestedWorkForNamedOrganizationsKeepsComparingWithTheContextItBeganUnder(): void
    {
        $this->context->enter(self::FIRST);

        $seen = $this->rows->actingFor(self::SECOND, fn (): array => [
            $this->rows->actingFor(self::FIRST, $this->rows->current(...)),
            $this->rows->current(),
        ]);

        $this->assertSame([self::FIRST, self::SECOND], $seen);
    }

    #[Test]
    public function aProvenKeyLastsAsLongAsTheReadAndMovesNoOrganization(): void
    {
        $this->context->enter(self::FIRST);

        $inside = $this->rows->provenBy(self::PERSON, fn (): array => [
            $this->rows->provenKey(),
            $this->rows->provenBy(self::SECOND, $this->rows->provenKey(...)),
            $this->rows->provenKey(),
            $this->rows->current(),
        ]);

        $this->assertSame([self::PERSON, self::SECOND, self::PERSON, self::FIRST], $inside);
        $this->assertSame(RowSecurityOrganization::NONE, $this->rows->provenKey());
    }

    #[Test]
    public function aProvenKeyEndsWhenTheReadThrows(): void
    {
        try {
            $this->rows->provenBy(self::PERSON, static fn (): never => throw new RuntimeException('the read failed'));
        } catch (RuntimeException $runtimeException) {
            $this->assertSame('the read failed', $runtimeException->getMessage());
        }

        $this->assertSame(RowSecurityOrganization::NONE, $this->rows->provenKey());
    }

    #[Test]
    public function nothingButAnIdIsAProvenKey(): void
    {
        $this->expectException(InvalidUuidException::class);

        $this->rows->provenBy('nope', $this->rows->provenKey(...));
    }
}
