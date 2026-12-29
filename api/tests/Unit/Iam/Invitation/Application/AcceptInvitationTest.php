<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Invitation\Application;

use Closure;
use DateTimeImmutable;
use Erpify\Iam\Identity\Application\JoinOrganization;
use Erpify\Iam\Identity\Application\RecordIdentityAudit;
use Erpify\Iam\Identity\Application\RecordRefusedAccountProof;
use Erpify\Iam\Identity\Application\SecondStep;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\Enum\IdentityStatus;
use Erpify\Iam\Identity\Domain\Exception\InvalidCurrentPassword;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Invitation\Application\AcceptanceProof;
use Erpify\Iam\Invitation\Application\AcceptInvitation;
use Erpify\Iam\Invitation\Domain\Entity\Invitation;
use Erpify\Iam\Invitation\Domain\Enum\InvitationStatus;
use Erpify\Iam\Invitation\Domain\Event\InvitationAccepted;
use Erpify\Iam\Invitation\Domain\Exception\InvalidToken;
use Erpify\Iam\Invitation\Domain\Exception\InvitationForExistingAccount;
use Erpify\Organization\Membership\Application\FindMembershipStanding;
use Erpify\Organization\Membership\Application\GrantMembership;
use Erpify\Organization\Membership\Domain\MembershipStanding;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Double\Tenancy\RecordingOrganizationScope;
use Erpify\Tests\Unit\Iam\Identity\Application\InMemoryIdentityRowLock;
use Erpify\Tests\Unit\Iam\Identity\Application\InMemoryUserRepository;
use Erpify\Tests\Unit\Iam\Identity\Application\RecordingIdentityAddressLock;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use Erpify\Tests\Unit\Iam\Invitation\Domain\Entity\Mother\InvitationMother;
use Erpify\Tests\Unit\Organization\Membership\Application\InMemoryMembershipRepository;
use Erpify\Tests\Unit\Organization\Organization\Application\InMemoryOrganizationRepository;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\RecordingAuditLogger;
use Erpify\Tests\Unit\Shared\Persistence\Double\LockOrderJournal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * Every ineligible-token case raises the SAME opaque {@see InvalidToken}, and every refusal leaves the invitation, the
 * person and the organization as they were, spends no key derivation and publishes nothing.
 *
 * Driven with the real {@see JoinOrganization}, so what is asserted is who ends up a member of what.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 * @SuppressWarnings("PHPMD.ExcessiveClassLength") one test per refusal, over the same collaborators
 * @SuppressWarnings("PHPMD.TooManyPublicMethods")
 */
#[CoversClass(AcceptInvitation::class)]
#[CoversClass(AcceptanceProof::class)]
#[CoversClass(RecordRefusedAccountProof::class)]
#[CoversClass(InvitationForExistingAccount::class)]
final class AcceptInvitationTest extends TestCase
{
    private const string NOW = '2026-07-13T10:00:00+00:00';

    private const string ORG_ID = FixedTenantContext::ORGANIZATION_ID;

    private int $kdfRuns = 0;

    /** @var list<string> the accounts whose credentials were asked about */
    private array $proven = [];

    private RecordingOrganizationScope $scope;

    private InMemoryMembershipRepository $memberships;

    private RecordingEventBus $eventBus;

    private RecordingIdentityAddressLock $addressLock;

    private RecordingAuditLogger $audit;

    protected function setUp(): void
    {
        parent::setUp();
        SystemClock::set(FixedClock::at(self::NOW));
        $this->scope = new RecordingOrganizationScope();
        $this->memberships = new InMemoryMembershipRepository();
        $this->eventBus = new RecordingEventBus();
        $this->addressLock = new RecordingIdentityAddressLock();
        $this->audit = new RecordingAuditLogger();
    }

    #[Test]
    public function somebodyNobodyKnewIsCreatedWithTheirPasswordAndJoinsWithTheRolesAsked(): void
    {
        [$invitation, $token] = InvitationMother::pendingWithToken(
            InvitationMother::DEFAULT_ID,
            InvitationMother::DEFAULT_ADDRESS,
            self::ORG_ID,
            null,
            Role::EDITOR,
        );
        $pendingId = $invitation->invitedUserId();
        $users = new InMemoryUserRepository();

        $accepted = $this->accept($invitation, $users, $token, $this->newPassword());

        $this->assertSame([self::ORG_ID], $this->scope->entered, 'it acts for the organization that invites');
        $this->assertSame([InvitationMother::DEFAULT_ADDRESS], $this->addressLock->held);
        $this->assertSame(1, $this->kdfRuns);
        $this->assertCount(1, $users->saved);
        $personId = (string) $users->saved[0]->getId();
        $this->assertNotSame($pendingId, $personId, 'the id the register showed told a newcomer from an account');
        $this->assertSame(IdentityStatus::ACTIVE, $users->saved[0]->status());
        $this->assertSame([self::ORG_ID => [Role::EDITOR]], $this->rolesOf($personId));
        $this->assertSame(InvitationStatus::ACCEPTED, $invitation->status());
        $this->assertSame($personId, $invitation->invitedUserId());
        $this->assertSame(InvitationMother::DEFAULT_ADDRESS, $accepted->email);
        $this->assertSame(self::ORG_ID, $accepted->organizationId);
        $this->assertTrue($accepted->secondStep->concerns($personId));
        $this->assertFalse($accepted->secondStep->codeAccepted);
        $this->assertCount(1, $this->eventBus->publishedEvents);
        $this->assertInstanceOf(InvitationAccepted::class, $this->eventBus->publishedEvents[0]);
    }

    #[Test]
    #[DataProvider('provideAnIdentityThatNeverHadAPasswordIsActivatedUnderItsOwnIdCases')]
    public function anIdentityThatNeverHadAPasswordIsActivatedUnderItsOwnId(IdentityStatus $status): void
    {
        $user = IdentityStatus::INVITED === $status ? $this->invited() : $this->revoked();
        [$invitation, $token] = InvitationMother::pendingWithToken();

        $this->accept($invitation, new InMemoryUserRepository($user), $token, $this->newPassword());

        $this->assertSame(IdentityStatus::ACTIVE, $user->status());
        $this->assertSame(UserMother::DEFAULT_ID, $invitation->invitedUserId());
        $this->assertSame([self::ORG_ID => []], $this->rolesOf(UserMother::DEFAULT_ID));
    }

    /**
     * @return iterable<string, array{IdentityStatus}>
     */
    public static function provideAnIdentityThatNeverHadAPasswordIsActivatedUnderItsOwnIdCases(): iterable
    {
        yield 'waiting' => [IdentityStatus::INVITED];
        yield 'whose invitation was withdrawn' => [IdentityStatus::REVOKED];
    }

    /** Whoever has an account proves it, and nothing of the account is written. */
    #[Test]
    public function anAccountThatProvesItselfJoinsAndKeepsItsPassword(): void
    {
        $user = $this->account();
        $users = new InMemoryUserRepository($user);
        [$invitation, $token] = InvitationMother::pendingWithToken();

        $accepted = $this->accept($invitation, $users, $token, $this->credentials());

        $this->assertSame([UserMother::DEFAULT_ID], $this->proven);
        $this->assertSame([], $users->saved);
        $this->assertSame(UserMother::DEFAULT_HASH, $user->passwordHash()?->toString());
        $this->assertSame([self::ORG_ID => []], $this->rolesOf(UserMother::DEFAULT_ID));
        $this->assertSame(UserMother::DEFAULT_ID, $invitation->invitedUserId());
        $this->assertTrue($accepted->secondStep->codeAccepted, 'the second step that was taken goes on to the session');
        $this->assertSame(0, $this->kdfRuns);
    }

    /** The link proves the mailbox, which is not enough to replace a password. */
    #[Test]
    public function aNewPasswordForAnAccountIsRefusedAndChangesNothing(): void
    {
        $user = $this->account();
        [$invitation, $token] = InvitationMother::pendingWithToken();

        $this->assertRefused(
            InvitationForExistingAccount::class,
            $invitation,
            new InMemoryUserRepository($user),
            $token,
            $this->newPassword(),
        );
        $this->assertSame(UserMother::DEFAULT_HASH, $user->passwordHash()?->toString());
    }

    #[Test]
    public function credentialsForAnAddressWithNoAccountAreAnsweredAsAWrongPassword(): void
    {
        foreach ([new InMemoryUserRepository(), new InMemoryUserRepository($this->invited())] as $users) {
            [$invitation, $token] = InvitationMother::pendingWithToken();

            $this->assertRefused(InvalidCurrentPassword::class, $invitation, $users, $token, $this->credentials());
        }
    }

    #[Test]
    public function whatTheProofThrowsLeavesAsItIsAndNothingIsWritten(): void
    {
        [$invitation, $token] = InvitationMother::pendingWithToken();

        $this->assertRefused(
            InvalidCurrentPassword::class,
            $invitation,
            new InMemoryUserRepository($this->account()),
            $token,
            AcceptanceProof::ofAccount(static fn (): SecondStep => throw new InvalidCurrentPassword()),
        );
    }

    /** Whoever invited would learn from it that the address has an account. */
    #[Test]
    public function aRefusedPasswordIsWrittenAboutTheAccountAndNeverWhereTheInvitationIsFrom(): void
    {
        $this->memberships->join(UserMother::DEFAULT_ID, FixedTenantContext::OTHER_ORGANIZATION_ID);
        [$invitation, $token] = InvitationMother::pendingWithToken();
        $wrong = AcceptanceProof::ofAccount(static fn (): SecondStep => throw new InvalidCurrentPassword());

        foreach ([new InMemoryUserRepository($this->account()), new InMemoryUserRepository()] as $users) {
            try {
                $this->accept($invitation, $users, $token, $wrong);
                $this->fail('a wrong password was accepted');
            } catch (InvalidCurrentPassword) {
                // Asserted below, over the two rows.
            }
        }

        $this->assertSame([FixedTenantContext::OTHER_ORGANIZATION_ID], $this->scope->entered);
        $this->assertCount(2, $this->audit->records);
        [$ofTheAccount, $ofNobody] = $this->audit->records;
        $this->assertSame('INVALID_CURRENT_PASSWORD', $ofTheAccount['action']);
        $this->assertSame(UserMother::DEFAULT_ID, $ofTheAccount['resource']?->id);
        $this->assertSame([], $ofTheAccount['metadata'], 'its organization would learn that another one invited it');
        $this->assertSame('INVALID_CURRENT_PASSWORD', $ofNobody['action']);
        $this->assertNull($ofNobody['resource']);
        $this->assertSame(['invitation_id' => InvitationMother::DEFAULT_ID], $ofNobody['metadata']);
    }

    #[Test]
    public function aDeactivatedAccountMeetsTheRefusalOfADeadLink(): void
    {
        foreach ([$this->newPassword(), $this->credentials()] as $proof) {
            $user = $this->account();
            $user->deactivate();
            [$invitation, $token] = InvitationMother::pendingWithToken();

            $this->assertRefused(InvalidToken::class, $invitation, new InMemoryUserRepository($user), $token, $proof);
        }
    }

    /**
     * Each of these spends nothing: a garbage token costing a key derivation would hand an anonymous caller a way to
     * keep the processor busy.
     */
    #[Test]
    public function aDeadLinkIsOneRefusalWhateverKilledIt(): void
    {
        [$expired, $expiredToken] = InvitationMother::pendingWithToken(
            expiresAt: new DateTimeImmutable('2026-07-10T10:00:00+00:00'),
        );
        [$accepted, $acceptedToken] = InvitationMother::pendingWithToken();
        $accepted->accept(UserMother::DEFAULT_ID);
        $accepted->pullDomainEvents();
        [$revoked, $revokedToken] = InvitationMother::pendingWithToken();
        $revoked->revoke();
        $revoked->pullDomainEvents();
        $pending = InvitationMother::pending();
        $id = InvitationMother::DEFAULT_ID;

        $dead = [
            'no separator' => [$pending, 'no-separator'],
            'no secret' => [$pending, $id . '.'],
            'no uuid' => [$pending, 'not-a-uuid.some-secret'],
            'no selector' => [$pending, '.secret'],
            'nobody sent it' => [$pending, '0190b1c2-d3e4-7f5a-8b6c-1d2e3f4a5bff.any-secret'],
            'wrong secret' => [$pending, $id . '.the-wrong-secret'],
            'lapsed' => [$expired, $expiredToken],
            'accepted' => [$accepted, $acceptedToken],
            'revoked' => [$revoked, $revokedToken],
        ];

        foreach ($dead as [$invitation, $token]) {
            foreach ([$this->newPassword(), $this->credentials()] as $proof) {
                $this->assertRefused(
                    InvalidToken::class,
                    $invitation,
                    new InMemoryUserRepository($this->account()),
                    $token,
                    $proof,
                );
                $this->assertSame([], $this->proven);
            }
        }
    }

    /** What is read before the locks is read again under them. */
    #[Test]
    public function anInvitationThatEndsWhileItWaitsForTheRowIsADeadLink(): void
    {
        [$invitation, $token] = InvitationMother::pendingWithToken();
        $invitations = new InMemoryInvitationRepository($invitation);
        $invitations->onLockedRead = static function () use ($invitation): void {
            $invitation->revoke();
        };
        $users = new InMemoryUserRepository();

        try {
            $this->useCase($invitations, $users)->accept($token, $this->newPassword());
            $this->fail('the link was accepted');
        } catch (InvalidToken) {
            $this->assertSame([], $users->saved);
            $this->assertSame([], $this->memberships->saved);
            $this->assertSame(0, $this->kdfRuns);
        }
    }

    #[Test]
    public function anAccountThatAppearsMeanwhileIsNotGivenANewPassword(): void
    {
        $user = $this->invited();
        $users = new InMemoryUserRepository($user);
        $users->onFindByEmailForUpdate = static function () use ($user): void {
            $user->activate(HashedPassword::fromHash('somebody-was-quicker'));
        };
        [$invitation, $token] = InvitationMother::pendingWithToken();

        $this->assertRefused(
            InvitationForExistingAccount::class,
            $invitation,
            $users,
            $token,
            $this->newPassword(),
        );
        $this->assertSame('somebody-was-quicker', $user->passwordHash()?->toString());
    }

    #[Test]
    public function anAccountDeactivatedMeanwhileIsADeadLink(): void
    {
        $user = $this->account();
        $users = new InMemoryUserRepository($user);
        $users->onFindByEmailForUpdate = static function () use ($user): void {
            $user->deactivate();
        };
        [$invitation, $token] = InvitationMother::pendingWithToken();

        $this->assertRefused(InvalidToken::class, $invitation, $users, $token, $this->credentials());
    }

    /** The order an erasure and a revocation take them in too. */
    #[Test]
    public function theAddressIsHeldThenTheInvitationThenThePerson(): void
    {
        $journal = new LockOrderJournal();
        [$invitation, $token] = InvitationMother::pendingWithToken();
        $invitations = new InMemoryInvitationRepository($invitation);
        $users = new InMemoryUserRepository($this->account());
        $invitations->lockOrderJournal = $journal;
        $users->lockOrderJournal = $journal;
        $this->addressLock->lockOrderJournal = $journal;

        $this->useCase($invitations, $users)->accept($token, $this->credentials());

        $this->assertSame(
            [
                LockOrderJournal::IDENTITY_ADDRESS,
                LockOrderJournal::IAM_INVITATION,
                LockOrderJournal::IDENTITY_USER,
            ],
            $journal->crossTableOrder(),
        );
    }

    /**
     * A write that fails after everything was decided. The store's exception reaches the caller unwrapped and no event
     * is published; that the rest is undone is the database's, and only a test against a real transaction shows it.
     */
    #[Test]
    public function itPropagatesAStoreFailureAndAnnouncesNothing(): void
    {
        [$invitation, $token] = InvitationMother::pendingWithToken();
        $invitations = new InMemoryInvitationRepository($invitation);
        $storeFailure = new RuntimeException('the invitation row could not be written');
        $invitations->onSave = static function () use ($storeFailure): never {
            throw $storeFailure;
        };

        try {
            $this->useCase($invitations, new InMemoryUserRepository())->accept($token, $this->newPassword());
            $this->fail('the failure was swallowed');
        } catch (RuntimeException $runtimeException) {
            // Identity rather than instance-of: raising an opaque InvalidToken instead would leave the caller unable
            // to tell a dead token from a database that is down.
            $this->assertSame($storeFailure, $runtimeException);
        }

        $this->assertSame(1, $this->kdfRuns);
        $this->assertSame([], $this->eventBus->publishedEvents);
    }

    /**
     * @param class-string<Throwable> $refusal
     */
    private function assertRefused(
        string $refusal,
        Invitation $invitation,
        InMemoryUserRepository $users,
        string $token,
        AcceptanceProof $proof,
    ): void {
        $invitations = new InMemoryInvitationRepository($invitation);
        $status = $invitation->status();
        $thrown = null;

        try {
            $this->useCase($invitations, $users)->accept($token, $proof);
        } catch (Throwable $throwable) {
            $thrown = $throwable;
        }

        $this->assertInstanceOf($refusal, $thrown);
        $this->assertSame(0, $this->kdfRuns);
        $this->assertSame($status, $invitation->status());
        $this->assertSame([], $invitations->saved);
        $this->assertSame([], $users->saved);
        $this->assertSame([], $this->memberships->saved);
        $this->assertSame([], $this->eventBus->publishedEvents);
    }

    private function accept(
        Invitation $invitation,
        InMemoryUserRepository $users,
        string $token,
        AcceptanceProof $proof,
    ): \Erpify\Iam\Invitation\Application\AcceptedInvitation {
        return $this->useCase(new InMemoryInvitationRepository($invitation), $users)->accept($token, $proof);
    }

    private function useCase(InMemoryInvitationRepository $invitations, InMemoryUserRepository $users): AcceptInvitation
    {
        return new AcceptInvitation(
            $invitations,
            new JoinOrganization(
                $users,
                new GrantMembership($this->memberships, new InMemoryOrganizationRepository()),
                new RecordingAuditLogger(),
                new InlineTransactionManager(),
                new FixedTenantContext(self::ORG_ID),
            ),
            $this->addressLock,
            $this->eventBus,
            new InlineTransactionManager(),
            new FixedClock(new DateTimeImmutable(self::NOW)),
            $this->scope,
            new RecordRefusedAccountProof(
                new InMemoryIdentityRowLock($users),
                new RecordIdentityAudit($this->audit, new FindMembershipStanding($this->memberships), $this->scope),
            ),
        );
    }

    /**
     * @return array<string, list<Role>>
     */
    private function rolesOf(string $userId): array
    {
        return \array_map(
            static fn (MembershipStanding $standing): array => $standing->roles,
            $this->memberships->standingsOf($userId),
        );
    }

    private function newPassword(): AcceptanceProof
    {
        return AcceptanceProof::withNewPassword($this->hash());
    }

    /**
     * @return Closure(): HashedPassword
     */
    private function hash(): Closure
    {
        return function (): HashedPassword {
            ++$this->kdfRuns;

            return HashedPassword::fromHash('a-precomputed-hash');
        };
    }

    /** Credentials that are right, with a code accepted. */
    private function credentials(): AcceptanceProof
    {
        return AcceptanceProof::ofAccount(function (string $userId): SecondStep {
            $this->proven[] = $userId;

            return SecondStep::accepted($userId);
        });
    }

    private function account(): User
    {
        return UserMother::create(email: InvitationMother::DEFAULT_ADDRESS);
    }

    private function invited(): User
    {
        return UserMother::invited(email: InvitationMother::DEFAULT_ADDRESS);
    }

    private function revoked(): User
    {
        return UserMother::revoked(email: InvitationMother::DEFAULT_ADDRESS);
    }
}
