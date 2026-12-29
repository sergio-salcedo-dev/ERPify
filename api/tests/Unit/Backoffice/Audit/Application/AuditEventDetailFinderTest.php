<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Backoffice\Audit\Application;

use DateTimeImmutable;
use Erpify\Backoffice\Audit\Application\AuditEventDetailFinder;
use Erpify\Backoffice\Audit\Domain\AuditEventDetail;
use Erpify\Backoffice\Audit\Domain\Exception\AuditEventNotFound;
use Erpify\Backoffice\Audit\Domain\Repository\AuditEventDetailRepository;
use Erpify\Shared\Uuid\Domain\InvalidUuidException;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(AuditEventDetailFinder::class)]
final class AuditEventDetailFinderTest extends TestCase
{
    private const string EVENT_ID = '0190abcd-1234-7abc-8def-001122334455';

    #[Test]
    public function itReturnsTheEventOfTheOrganizationInContext(): void
    {
        $detail = $this->detail();

        $this->assertSame($detail, $this->finderOver($detail, new FixedTenantContext())->find(self::EVENT_ID));
    }

    #[Test]
    public function anEventOfAnotherOrganizationIsAbsent(): void
    {
        $finder = $this->finderOver(
            $this->detail(),
            new FixedTenantContext(FixedTenantContext::OTHER_ORGANIZATION_ID),
        );

        $this->expectException(AuditEventNotFound::class);

        $finder->find(self::EVENT_ID);
    }

    #[Test]
    public function aMalformedIdIsRefusedBeforeAnyLookup(): void
    {
        $repository = $this->createMock(AuditEventDetailRepository::class);
        $repository->expects($this->never())->method('findById');

        $this->expectException(InvalidUuidException::class);

        (new AuditEventDetailFinder($repository, new FixedTenantContext()))->find('not-a-uuid');
    }

    private function finderOver(AuditEventDetail $detail, FixedTenantContext $context): AuditEventDetailFinder
    {
        $repository = $this->createStub(AuditEventDetailRepository::class);
        $repository->method('findById')->willReturnMap([
            [FixedTenantContext::ORGANIZATION_ID, self::EVENT_ID, $detail],
        ]);

        return new AuditEventDetailFinder($repository, $context);
    }

    private function detail(): AuditEventDetail
    {
        return new AuditEventDetail(
            id: self::EVENT_ID,
            occurredOn: new DateTimeImmutable('2026-03-02T10:11:12.123456+00:00'),
            level: 'change',
            action: 'BANK_UPDATED',
            actorType: 'system',
            actorId: null,
            correlationId: null,
            resourceType: null,
            resourceId: null,
            actorErased: false,
            resourceErased: false,
            metadata: [],
        );
    }
}
