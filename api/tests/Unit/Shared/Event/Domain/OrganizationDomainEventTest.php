<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Event\Domain;

use Erpify\Backoffice\Bank\Domain\Event\BankDeletedDomainEvent;
use Erpify\Shared\Event\Domain\OrganizationDomainEvent;
use Erpify\Shared\Uuid\Domain\InvalidUuidException;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(OrganizationDomainEvent::class)]
final class OrganizationDomainEventTest extends TestCase
{
    #[Test]
    public function itNamesTheOrganizationItIsGivenAndLeavesTheOriginalAlone(): void
    {
        $event = $this->event();

        $owned = $event->ofOrganization(FixedTenantContext::ORGANIZATION_ID);

        $this->assertTrue($owned->namesAnOrganization());
        $this->assertSame(FixedTenantContext::ORGANIZATION_ID, $owned->organizationId());
        $this->assertSame($event->eventId(), $owned->eventId());
        $this->assertFalse($event->namesAnOrganization());
    }

    #[Test]
    public function anEventOfNobodySaysWhichEventItIs(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('"erpify.backoffice.bank.deleted" names no organization.');

        $this->event()->organizationId();
    }

    #[Test]
    public function anOrganizationThatIsNoIdIsRefused(): void
    {
        $this->expectException(InvalidUuidException::class);

        $this->event()->ofOrganization('acme');
    }

    private function event(): BankDeletedDomainEvent
    {
        return new BankDeletedDomainEvent(Uuid::generate());
    }
}
