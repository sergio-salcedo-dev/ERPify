<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Invitation;

use Doctrine\DBAL\Connection;
use Erpify\Iam\Identity\Application\SecondStep;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine\DbalIdentityAddressLock;
use Erpify\Iam\Invitation\Application\AcceptanceProof;
use Erpify\Iam\Invitation\Application\AcceptInvitation;
use Erpify\Iam\Invitation\Application\ResendInvitation;
use Erpify\Iam\Invitation\Application\RevokeInvitation;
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
 * An address nobody has is invited twice at the same time. By two organizations, each has its own invitation and none
 * is told of the other's; by one, the second is refused.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the acts of both organizations and of the invited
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
    public function eachOrganizationHasItsInvitationAndThePersonAcceptsBoth(): void
    {
        $ours = null;
        $rival = $this->service(TransactionManager::class)->transactional(function () use (&$ours): Process {
            $ours = $this->service(SendInvitation::class)->invite(self::ADDRESS, Role::EDITOR)->acceptToken;
            // The same address in another case, because an address is one whatever its case.
            $rival = $this->rival('invite', FixedTenantContext::OTHER_ORGANIZATION_ID, 'Fresh@Erpify.test');
            $this->untilItWaitsFor($this->connection, $rival);

            return $rival;
        });

        $this->assertSame('done', $this->outcomeOf($rival));
        $owner = OwnerConnection::beside($this->connection);
        $this->assertSame([], $owner->fetchFirstColumn('SELECT email FROM identity_user'));
        $this->assertSame([], $owner->fetchFirstColumn('SELECT organization_id FROM membership'));
        $this->assertSame(
            [
                FixedTenantContext::ORGANIZATION_ID => self::ADDRESS,
                FixedTenantContext::OTHER_ORGANIZATION_ID => self::ADDRESS,
            ],
            $owner->fetchAllKeyValue('SELECT organization_id, address FROM iam_invitation ORDER BY organization_id'),
        );
        $this->assertSame(2, $owner->fetchOne('SELECT COUNT(DISTINCT invited_user_id) FROM iam_invitation'));

        $this->assertIsString($ours);
        $this->service(AcceptInvitation::class)->accept($ours, AcceptanceProof::withNewPassword(
            static fn (): HashedPassword => HashedPassword::fromHash('chosen-once'),
        ));
        $this->enterOrganization(FixedTenantContext::OTHER_ORGANIZATION_ID);
        $theirs = $this->service(ResendInvitation::class)->resendForInvitedUser($this->pendingId())->acceptToken;
        $this->service(AcceptInvitation::class)->accept($theirs, AcceptanceProof::ofAccount(
            static fn (string $accountId): SecondStep => SecondStep::notRequired($accountId),
        ));

        $this->assertSame([self::ADDRESS], $owner->fetchFirstColumn('SELECT email FROM identity_user'));
        $this->assertSame(
            [FixedTenantContext::ORGANIZATION_ID, FixedTenantContext::OTHER_ORGANIZATION_ID],
            $owner->fetchFirstColumn('SELECT organization_id FROM membership ORDER BY organization_id'),
        );
    }

    #[Test]
    public function oneOrganizationTakingItsOwnBackLeavesTheOthersToBeAccepted(): void
    {
        $this->service(SendInvitation::class)->invite(self::ADDRESS, Role::EDITOR);
        $this->service(RevokeInvitation::class)->revokeForInvitedUser($this->pendingId());
        $this->enterOrganization(FixedTenantContext::OTHER_ORGANIZATION_ID);
        $theirs = $this->service(SendInvitation::class)->invite(self::ADDRESS, Role::VIEWER)->acceptToken;
        $this->enterOrganization();
        $ours = $this->service(SendInvitation::class)->invite(self::ADDRESS, Role::EDITOR)->acceptToken;
        $this->service(RevokeInvitation::class)->revoke(\explode('.', $ours)[0]);

        $accepted = $this->service(AcceptInvitation::class)->accept($theirs, AcceptanceProof::withNewPassword(
            static fn (): HashedPassword => HashedPassword::fromHash('chosen-once'),
        ));

        $this->assertSame(FixedTenantContext::OTHER_ORGANIZATION_ID, $accepted->organizationId);
        $this->assertSame(
            [FixedTenantContext::OTHER_ORGANIZATION_ID],
            OwnerConnection::beside($this->connection)->fetchFirstColumn('SELECT organization_id FROM membership'),
        );
    }

    #[Test]
    public function theSecondInvitationOfOneOrganizationIsRefused(): void
    {
        $rival = $this->service(TransactionManager::class)->transactional(function (): Process {
            $this->service(SendInvitation::class)->invite(self::ADDRESS, Role::EDITOR);
            $rival = $this->rival('invite', FixedTenantContext::ORGANIZATION_ID, 'Fresh@Erpify.test');
            $this->untilItWaitsFor($this->connection, $rival);

            return $rival;
        });

        $this->assertSame('validation-failed', $this->outcomeOf($rival));
        $this->assertSame(
            1,
            OwnerConnection::beside($this->connection)->fetchOne('SELECT COUNT(*) FROM iam_invitation'),
        );
    }

    private function pendingId(): string
    {
        $id = OwnerConnection::beside($this->connection)->fetchOne(
            "SELECT invited_user_id FROM iam_invitation WHERE status = 'SENT'",
        );
        $this->assertIsString($id);

        return $id;
    }

    private function empty(): void
    {
        OwnerConnection::beside($this->connection)->executeStatement(
            'TRUNCATE iam_invitation, iam_session, membership, organization, identity_user, event_store, audit_log '
            . 'CASCADE',
        );
    }
}
