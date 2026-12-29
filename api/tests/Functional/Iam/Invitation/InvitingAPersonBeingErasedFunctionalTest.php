<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Invitation;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Application\FulfilIdentityErasure;
use Erpify\Iam\Identity\Application\InviteUser;
use Erpify\Iam\Identity\Application\ResweepErasedSubjects;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Iam\Invitation\Application\SendInvitation;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\DataFixtures\UserFixtureFactory;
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
 * One organization invites a person while another erases them. Whichever gets there first, no invitation is left
 * naming somebody who no longer exists.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") two use cases of two contexts, and the sweep that follows them
 */
#[CoversClass(SendInvitation::class)]
#[CoversClass(InviteUser::class)]
#[CoversClass(ResweepErasedSubjects::class)]
final class InvitingAPersonBeingErasedFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;
    use RunsARivalProcess;
    use SeatsAnOrganization;

    private const string ADDRESS = 'being-erased@erpify.test';

    private Connection $connection;

    private Connection $owner;

    private string $person;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = $this->service(Connection::class);
        $this->owner = OwnerConnection::beside($this->connection);
        $this->empty();
        $this->seatOrganization(FixedTenantContext::OTHER_ORGANIZATION_ID);
        $this->enterOrganization();
        $this->person = Uuid::generate();
        $user = UserFixtureFactory::create($this->person, self::ADDRESS, 'a-password', [Role::VIEWER->value]);
        $user->pullDomainEvents();
        $this->service(UserRepository::class)->save($user);
    }

    protected function tearDown(): void
    {
        $this->empty();
        parent::tearDown();
    }

    #[Test]
    public function anInvitationThatWaitedForTheErasureIsForAnAddressNobodyHas(): void
    {
        $this->seatMember($this->person);

        $rival = $this->service(TransactionManager::class)->transactional(function (): Process {
            $this->service(FulfilIdentityErasure::class)->execute($this->person);
            $rival = $this->rival('invite', FixedTenantContext::OTHER_ORGANIZATION_ID, self::ADDRESS);
            $this->untilItWaitsFor($this->connection, $rival);

            return $rival;
        });

        $this->assertSame('done', $this->outcomeOf($rival));
        $invited = $this->invited();
        $this->assertCount(1, $invited);
        $this->assertNotContains($this->person, $invited);
        $this->assertSame($invited, $this->owner->fetchFirstColumn('SELECT id FROM identity_user'));
    }

    /**
     * The erasure looks for invitations before it waits for the person, so it cannot see the one it waited for. The
     * sweep that repeats it does.
     */
    #[Test]
    public function anInvitationTheErasureWaitedForIsDeletedByTheSweepThatRepeatsIt(): void
    {
        $this->seatMember($this->person, FixedTenantContext::OTHER_ORGANIZATION_ID);

        $rival = $this->service(TransactionManager::class)->transactional(function (): Process {
            $this->service(SendInvitation::class)->invite(self::ADDRESS, Role::EDITOR);
            $rival = $this->rival('erase', FixedTenantContext::OTHER_ORGANIZATION_ID, $this->person);
            $this->untilItWaitsFor($this->connection, $rival);

            return $rival;
        });

        $this->assertSame('done', $this->outcomeOf($rival));
        $this->assertSame([], $this->owner->fetchFirstColumn('SELECT id FROM identity_user'));
        $this->assertSame([$this->person], $this->invited());

        // The worker clears it after each message, so the sweep never meets the person this process still remembers.
        $this->service(EntityManagerInterface::class)->clear();
        $this->service(ResweepErasedSubjects::class)->resweep();

        $this->assertSame([], $this->invited());
    }

    /**
     * @return list<mixed>
     */
    private function invited(): array
    {
        return $this->owner->fetchFirstColumn('SELECT invited_user_id FROM iam_invitation');
    }

    private function empty(): void
    {
        $this->owner->executeStatement(
            'TRUNCATE iam_invitation, iam_session, membership, organization, identity_user, event_store, audit_log, '
            . 'identity_erasure_resweep CASCADE',
        );
    }
}
