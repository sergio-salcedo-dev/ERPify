<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Erpify\Iam\Identity\Application\EraseSubjectInvitations;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Invitation\Domain\Entity\Invitation;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use Erpify\Tests\Unit\Iam\Invitation\Application\InMemoryInvitationRepository;
use Erpify\Tests\Unit\Iam\Invitation\Domain\Entity\Mother\InvitationMother;
use Erpify\Tests\Unit\Shared\Persistence\Double\LockOrderJournal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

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
            ->erase(UserMother::DEFAULT_ID, FixedTenantContext::ORGANIZATION_ID)
        ;

        $this->assertSame([2, 2], [$erased->ownedHere, $erased->total]);
        $this->assertNull($this->invitations->findByIdFresh(self::OURS));
        $this->assertInstanceOf(Invitation::class, $this->invitations->findByIdFresh(self::THEIRS));
    }

    public function testTheOperatorEndsThemAll(): void
    {
        $erased = SubjectInvitations::erasureOver(
            new InMemoryUserRepository(UserMother::create()),
            $this->invitations,
        )->erase(UserMother::DEFAULT_ID, null);

        $this->assertSame(3, $erased->total);
        $this->assertNull($this->invitations->findByIdFresh(self::THEIRS));
    }

    /** The entry of an organization says how many were its own, and the operator is told all that went. */
    public function testAnAcceptedInvitationOfAnotherOrganizationGoesAndIsNotCountedAsOurs(): void
    {
        $this->invitations->save(InvitationMother::acceptedBy(
            UserMother::DEFAULT_ID,
            organizationId: FixedTenantContext::OTHER_ORGANIZATION_ID,
        ));

        $erased = SubjectInvitations::erasureOver(new InMemoryUserRepository(UserMother::create()), $this->invitations)
            ->erase(UserMother::DEFAULT_ID, FixedTenantContext::ORGANIZATION_ID)
        ;

        $this->assertSame([2, 3], [$erased->ownedHere, $erased->total]);
    }

    public function testTheAddressIsHeldBeforeAnyRowIsLocked(): void
    {
        $addressLock = new RecordingIdentityAddressLock();
        $journal = new LockOrderJournal();
        $users = new InMemoryUserRepository(UserMother::create());
        $users->lockOrderJournal = $journal;
        $addressLock->lockOrderJournal = $journal;
        $this->invitations->lockOrderJournal = $journal;

        SubjectInvitations::erasureOver($users, $this->invitations, addressLock: $addressLock)
            ->erase(UserMother::DEFAULT_ID, null)
        ;

        $this->assertSame([UserMother::DEFAULT_EMAIL], $addressLock->held);
        $this->assertSame(
            [LockOrderJournal::IDENTITY_ADDRESS, LockOrderJournal::IAM_INVITATION],
            $journal->crossTableOrder(),
        );
    }

    public function testAnAddressStoredWithACharacterNoLongerAdmittedIsStillErased(): void
    {
        $stored = "ali\u{2028}ce@erpify.test";
        $user = UserMother::create();
        // No factory admits it: the row was written when the value object did.
        (new ReflectionProperty(User::class, 'email'))->setValue($user, $stored);

        $addressLock = new RecordingIdentityAddressLock();
        $erased = SubjectInvitations::erasureOver(
            new InMemoryUserRepository($user),
            $this->invitations,
            addressLock: $addressLock,
        )->erase(UserMother::DEFAULT_ID, FixedTenantContext::ORGANIZATION_ID);

        $this->assertSame([$stored], $addressLock->held);
        $this->assertGreaterThan(0, $erased->total);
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

        $this->assertSame(1, $erasure->erase($pending->invitedUserId(), null)->total);
        $this->assertSame(0, $erasure->erase(Uuid::generate(), null)->total);
        $this->assertSame([InvitationMother::DEFAULT_ADDRESS], $addressLock->held, 'only the first id shows one');
    }

    /** Given the id one of them shows, the operator ends them all and an administrator their own. */
    public function testThePendingIdOfAnAddressWithNoAccountReachesAsFarAsWhoErases(): void
    {
        $ours = $this->invitations->findByIdFresh(self::OURS);
        $this->assertInstanceOf(Invitation::class, $ours);
        $nobody = new InMemoryUserRepository();

        SubjectInvitations::erasureOver($nobody, $this->invitations)
            ->erase($ours->invitedUserId(), FixedTenantContext::ORGANIZATION_ID)
        ;
        $this->assertInstanceOf(Invitation::class, $theirs = $this->invitations->findByIdFresh(self::THEIRS));
        $this->assertNull($this->invitations->findByIdFresh(self::OURS));

        $this->invitations->save(InvitationMother::pending(self::OURS, UserMother::DEFAULT_EMAIL));
        SubjectInvitations::erasureOver($nobody, $this->invitations)
            ->erase($theirs->invitedUserId(), null)
        ;
        $this->assertNull($this->invitations->findByIdFresh(self::OURS));
        $this->assertNull($this->invitations->findByIdFresh(self::THEIRS));
    }
}
