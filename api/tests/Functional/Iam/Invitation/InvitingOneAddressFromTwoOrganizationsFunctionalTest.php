<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Invitation;

use Doctrine\DBAL\Connection;
use Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine\DbalIdentityAddressLock;
use Erpify\Iam\Invitation\Application\SendInvitation;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\Iam\RunsARivalProcess;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Process\Process;

/**
 * Two organizations invite an address nobody had, at the same time: one identity is created, by one of the two
 * invitations, and neither organization is told that the other was there.
 *
 * @internal
 */
#[CoversClass(SendInvitation::class)]
#[CoversClass(DbalIdentityAddressLock::class)]
final class InvitingOneAddressFromTwoOrganizationsFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;
    use RunsARivalProcess;
    use SeatsAnOrganization;

    private const string ADDRESS = 'fresh@erpify.test';

    private Connection $connection;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = $this->service(Connection::class);
        $this->empty();
        $this->seatOrganization(FixedTenantContext::OTHER_ORGANIZATION_ID);
        $this->enterOrganization();
    }

    protected function tearDown(): void
    {
        $this->empty();
        parent::tearDown();
    }

    #[Test]
    public function oneInvitationCreatesTheIdentityAndTheOtherIsForAPersonAlreadyKnown(): void
    {
        $rival = $this->service(TransactionManager::class)->transactional(function (): Process {
            $this->service(SendInvitation::class)->invite(self::ADDRESS, Role::EDITOR);
            // The same address in another case, because an address is one whatever its case.
            $rival = $this->rival('invite', FixedTenantContext::OTHER_ORGANIZATION_ID, 'Fresh@Erpify.test');
            $this->untilItWaitsFor($this->connection, $rival);

            return $rival;
        });

        $this->assertSame('done', $this->outcomeOf($rival));
        $owner = OwnerConnection::beside($this->connection);
        $this->assertSame([self::ADDRESS], $owner->fetchFirstColumn('SELECT email FROM identity_user'));
        $this->assertSame(
            [
                FixedTenantContext::ORGANIZATION_ID => true,
                FixedTenantContext::OTHER_ORGANIZATION_ID => false,
            ],
            $owner->fetchAllKeyValue(
                'SELECT organization_id, provisions_identity FROM iam_invitation ORDER BY organization_id',
            ),
        );
        $this->assertSame(
            [FixedTenantContext::ORGANIZATION_ID],
            $owner->fetchFirstColumn('SELECT organization_id FROM membership'),
        );
    }

    private function empty(): void
    {
        OwnerConnection::beside($this->connection)->executeStatement(
            'TRUNCATE iam_invitation, iam_session, membership, organization, identity_user, event_store, audit_log '
            . 'CASCADE',
        );
    }
}
