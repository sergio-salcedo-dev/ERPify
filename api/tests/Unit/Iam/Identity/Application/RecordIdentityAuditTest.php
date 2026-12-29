<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Erpify\Iam\Identity\Application\FulfilIdentityErasure;
use Erpify\Iam\Identity\Application\RecordIdentityAudit;
use Erpify\Organization\Membership\Application\FindMembershipStanding;
use Erpify\Organization\Membership\Domain\Entity\Membership;
use Erpify\Shared\Audit\Application\AuditLogger;
use Erpify\Shared\Audit\Domain\AuditLevel;
use Erpify\Shared\Audit\Domain\AuditResource;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Double\Tenancy\RecordingOrganizationScope;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use Erpify\Tests\Unit\Organization\Membership\Application\InMemoryMembershipRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(RecordIdentityAudit::class)]
final class RecordIdentityAuditTest extends TestCase
{
    /**
     * @param list<string> $memberOf
     */
    #[Test]
    #[DataProvider('provideARowIsWrittenForTheOnlyOrganizationOfThePersonCases')]
    public function aRowIsWrittenForTheOnlyOrganizationOfThePerson(array $memberOf, ?string $writtenFor): void
    {
        $scope = new RecordingOrganizationScope();
        $written = [];
        $logger = $this->createStub(AuditLogger::class);
        $logger->method('log')->willReturnCallback(
            static function (
                string $action,
                AuditLevel $level,
                ?AuditResource $resource,
                array $metadata,
            ) use (
                &$written,
                $scope
            ): void {
                $written[] = [$scope->current, $action, $level, $resource?->type, $resource?->id, $metadata];
            },
        );

        $this->recorder($logger, $scope, $memberOf)->record('USER_LOCKED', UserMother::DEFAULT_ID, ['kind' => 'a']);

        $this->assertSame([[
            $writtenFor,
            'USER_LOCKED',
            AuditLevel::SECURITY,
            FulfilIdentityErasure::SUBJECT_RESOURCE_TYPE,
            UserMother::DEFAULT_ID,
            ['kind' => 'a'],
        ]], $written);
        $this->assertNull($scope->current, 'the organization is put away with the row');
    }

    /**
     * @return iterable<string, array{list<string>, ?string}>
     */
    public static function provideARowIsWrittenForTheOnlyOrganizationOfThePersonCases(): iterable
    {
        yield 'one' => [[FixedTenantContext::ORGANIZATION_ID], FixedTenantContext::ORGANIZATION_ID];
        yield 'none' => [[], null];
        yield 'several' => [[FixedTenantContext::ORGANIZATION_ID, FixedTenantContext::OTHER_ORGANIZATION_ID], null];
    }

    #[Test]
    public function aRowOfNobodyNamesNoResourceAndNoOrganization(): void
    {
        $scope = new RecordingOrganizationScope();
        $logger = $this->createMock(AuditLogger::class);
        $logger->expects($this->once())->method('log')->with('PASSWORD_RECOVERY_THROTTLED', AuditLevel::SECURITY);

        $this->recorder($logger, $scope, [FixedTenantContext::ORGANIZATION_ID])
            ->recordOfNobody('PASSWORD_RECOVERY_THROTTLED')
        ;
    }

    /**
     * @param list<string> $memberOf
     */
    private function recorder(
        AuditLogger $logger,
        RecordingOrganizationScope $scope,
        array $memberOf,
    ): RecordIdentityAudit {
        $memberships = new InMemoryMembershipRepository();

        foreach ($memberOf as $organizationId) {
            $memberships->save(Membership::grant(Uuid::generate(), UserMother::DEFAULT_ID, $organizationId));
        }

        return new RecordIdentityAudit($logger, new FindMembershipStanding($memberships), $scope);
    }
}
