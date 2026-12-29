<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Invitation;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Erpify\Iam\Invitation\Application\PurgeUserInvitations;
use Erpify\Iam\Invitation\Application\ResendInvitation;
use Erpify\Iam\Invitation\Domain\Repository\ExpiredInvitations;
use Erpify\Iam\Invitation\Infrastructure\Persistence\Doctrine\DbalExpiredInvitations;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\Iam\RunsARivalProcess;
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
    use RunsARivalProcess;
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

    /**
     * Two lapsed invitations to one address, the one of the organization that an erasure takes first with the higher
     * id. A sweep that waited would hold the lower one meanwhile, and the erasure would then wait for the sweep.
     */
    public function testItWaitsForNobodyAndNobodyWaitsForIt(): void
    {
        $lapsed = '2000-01-01 00:00:00';
        $this->plant('low', $lapsed, organizationId: FixedTenantContext::OTHER_ORGANIZATION_ID, address: 'one');
        $this->plant('sent-again', $lapsed, address: 'other');
        $high = $this->plant('high', $lapsed, address: 'one');
        $connection = $this->service(Connection::class);
        $this->enterOrganization();

        $transactions = $this->service(TransactionManager::class);
        $outcome = $transactions->transactional(function () use ($connection, $high): string {
            $this->service(ResendInvitation::class)->resend($this->idOf('sent-again'));
            $connection->executeStatement('SELECT id FROM iam_invitation WHERE id = ? FOR UPDATE', [$high]);
            $sweep = $this->rival('end-expired-invitations', FixedTenantContext::ORGANIZATION_ID, 'nobody');

            while ($sweep->isRunning() && 0 === $this->waitingFor($connection, $this->pidOf($connection))) {
                \usleep(20_000);
            }

            $this->service(PurgeUserInvitations::class)->purgeEveryPendingTo('one@erpify.test');

            return $this->outcomeOf($sweep);
        });

        $this->assertSame('done', $outcome);
        $this->assertSame(
            [['EXPIRED', null], ['SENT', 'other@erpify.test']],
            $this->owner->fetchAllNumeric('SELECT status, address FROM iam_invitation ORDER BY status'),
        );
    }

    private function pidOf(Connection $connection): mixed
    {
        return $connection->fetchOne('SELECT pg_backend_pid()');
    }

    private function idOf(string $name): string
    {
        $id = $this->owner->fetchOne('SELECT id FROM iam_invitation WHERE token_hash = ?', [$name]);
        $this->assertIsString($id);

        return $id;
    }

    private function plant(
        string $name,
        string $expiresAt,
        string $status = 'SENT',
        string $organizationId = FixedTenantContext::ORGANIZATION_ID,
        ?string $address = null,
    ): string {
        $id = Uuid::generate();
        $pending = 'SENT' === $status;
        $this->owner->executeStatement(
            'INSERT INTO iam_invitation (id, organization_id, invited_user_id, token_hash, expires_at, status, '
            . 'address, roles, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, now(), now())',
            [
                $id,
                $organizationId,
                Uuid::generate(),
                $name,
                $expiresAt,
                $status,
                $pending ? ($address ?? $name) . '@erpify.test' : null,
                $pending ? '["VIEWER"]' : null,
            ],
        );

        return $id;
    }
}
