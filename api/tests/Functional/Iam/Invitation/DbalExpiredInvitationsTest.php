<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Invitation;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Erpify\Iam\Invitation\Domain\Repository\ExpiredInvitations;
use Erpify\Iam\Invitation\Infrastructure\Persistence\Doctrine\DbalExpiredInvitations;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * @internal
 */
#[CoversClass(DbalExpiredInvitations::class)]
final class DbalExpiredInvitationsTest extends KernelTestCase
{
    use ResolvesContainerServices;
    use SeatsAnOrganization;

    private Connection $owner;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->owner = OwnerConnection::beside($this->service(Connection::class));
        $this->owner->executeStatement('TRUNCATE iam_invitation');
        $this->seatOrganization();
        $this->seatOrganization(FixedTenantContext::OTHER_ORGANIZATION_ID);
    }

    protected function tearDown(): void
    {
        $this->owner->executeStatement('TRUNCATE iam_invitation');
        parent::tearDown();
    }

    public function testTheLapsedOnesOfEveryOrganizationForgetWhomTheyWereForAndTheRestStay(): void
    {
        $lapsed = '2026-06-30 23:59:59';
        $this->plant('ours', $lapsed);
        $this->plant('theirs', $lapsed, organizationId: FixedTenantContext::OTHER_ORGANIZATION_ID);
        $this->plant('recent', '2026-07-01 00:00:00');
        $this->plant('revoked', $lapsed, 'REVOKED');
        $this->plant('accepted', $lapsed, 'ACCEPTED');
        $before = new DateTimeImmutable('2026-07-01T00:00:00+00:00');
        $expired = $this->service(ExpiredInvitations::class);

        $this->assertSame(2, $expired->endLapsedBefore($before));
        $this->assertSame(0, $expired->endLapsedBefore($before));

        $this->assertSame(
            [
                ['accepted', 'ACCEPTED', null, null],
                ['ours', 'EXPIRED', null, null],
                ['recent', 'SENT', 'recent@erpify.test', '["VIEWER"]'],
                ['revoked', 'REVOKED', null, null],
                ['theirs', 'EXPIRED', null, null],
            ],
            $this->owner->fetchAllNumeric(
                'SELECT token_hash, status, address, roles FROM iam_invitation ORDER BY token_hash COLLATE "C"',
            ),
        );
    }

    private function plant(
        string $name,
        string $expiresAt,
        string $status = 'SENT',
        string $organizationId = FixedTenantContext::ORGANIZATION_ID,
    ): void {
        $pending = 'SENT' === $status;
        $this->owner->executeStatement(
            'INSERT INTO iam_invitation (id, organization_id, invited_user_id, token_hash, expires_at, status, '
            . 'address, roles, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, now(), now())',
            [
                Uuid::generate(),
                $organizationId,
                Uuid::generate(),
                $name,
                $expiresAt,
                $status,
                $pending ? $name . '@erpify.test' : null,
                $pending ? '["VIEWER"]' : null,
            ],
        );
    }
}
