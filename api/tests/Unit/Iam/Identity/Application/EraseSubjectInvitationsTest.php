<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Erpify\Iam\Identity\Application\AccountActPolicy;
use Erpify\Iam\Identity\Application\EraseSubjectInvitations;
use Erpify\Iam\Invitation\Domain\Entity\Invitation;
use Erpify\Organization\Membership\Application\OrganizationMembers;
use Erpify\Shared\Audit\Domain\ActorContext;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use Erpify\Tests\Unit\Iam\Invitation\Application\InMemoryInvitationRepository;
use Erpify\Tests\Unit\Iam\Invitation\Domain\Entity\Mother\InvitationMother;
use Erpify\Tests\Unit\Organization\Membership\Application\InMemoryMembershipRepository;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\FixedActorContextFactory;
use Erpify\Tests\Unit\Shared\Persistence\Double\LockOrderJournal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") every collaborator is a double of its own
 */
#[CoversClass(EraseSubjectInvitations::class)]
final class EraseSubjectInvitationsTest extends TestCase
{
    private const string OURS = '0190b1c2-d3e4-7f5a-8b6c-1d2e3f4a5b01';

    private const string THEIRS = '0190b1c2-d3e4-7f5a-8b6c-1d2e3f4a5b02';

    private InMemoryInvitationRepository $invitations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->invitations = new InMemoryInvitationRepository(
            InvitationMother::acceptedBy(UserMother::DEFAULT_ID),
            InvitationMother::pending(self::OURS, UserMother::DEFAULT_EMAIL),
            InvitationMother::pending(
                self::THEIRS,
                UserMother::DEFAULT_EMAIL,
                FixedTenantContext::OTHER_ORGANIZATION_ID,
            ),
        );
    }

    /** It is not theirs to end, and what the act reports says nothing of it. */
    public function testAnAdministratorLeavesThePendingInvitationOfAnotherOrganization(): void
    {
        $erased = SubjectInvitations::erasureOver(new InMemoryUserRepository(UserMother::create()), $this->invitations)
            ->erase(UserMother::DEFAULT_ID)
        ;

        $this->assertSame(2, $erased);
        $this->assertNull($this->invitations->findByIdFresh(self::OURS));
        $this->assertInstanceOf(Invitation::class, $this->invitations->findByIdFresh(self::THEIRS));
    }

    public function testTheOperatorEndsThemAll(): void
    {
        $erased = SubjectInvitations::erasureOver(
            new InMemoryUserRepository(UserMother::create()),
            $this->invitations,
            $this->theOperator(),
        )->erase(UserMother::DEFAULT_ID);

        $this->assertSame(3, $erased);
        $this->assertNull($this->invitations->findByIdFresh(self::THEIRS));
    }

    public function testTheAddressIsHeldBeforeAnyRowIsLocked(): void
    {
        $addressLock = new RecordingIdentityAddressLock();
        $journal = new LockOrderJournal();
        $users = new InMemoryUserRepository(UserMother::create());
        $users->lockOrderJournal = $journal;
        $this->invitations->lockOrderJournal = $journal;

        SubjectInvitations::erasureOver($users, $this->invitations, addressLock: $addressLock)
            ->erase(UserMother::DEFAULT_ID)
        ;

        $this->assertSame([UserMother::DEFAULT_EMAIL], $addressLock->held);
        $this->assertSame([LockOrderJournal::IAM_INVITATION], $journal->crossTableOrder());
    }

    /** What the register shows as pending has an id nobody has, and erasing it ends the invitation. */
    public function testAnIdNobodyHasEndsThePendingInvitationItShows(): void
    {
        $pending = InvitationMother::pending(Uuid::generate());
        $addressLock = new RecordingIdentityAddressLock();
        $erasure = SubjectInvitations::erasureOver(
            new InMemoryUserRepository(),
            new InMemoryInvitationRepository($pending),
            addressLock: $addressLock,
        );

        $this->assertSame(1, $erasure->erase($pending->invitedUserId()));
        $this->assertSame(0, $erasure->erase(Uuid::generate()));
        $this->assertSame([], $addressLock->held);
    }

    private function theOperator(): AccountActPolicy
    {
        return new AccountActPolicy(
            new EverybodyIsOfTheOrganization(),
            new OrganizationMembers(new InMemoryMembershipRepository(), new FixedTenantContext()),
            new FixedActorContextFactory(ActorContext::system()),
        );
    }
}
