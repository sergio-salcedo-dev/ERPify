<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Closure;
use Erpify\Iam\Identity\Application\AdministrationLock;
use Erpify\Iam\Identity\Application\ChangeUserStatus;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\Enum\IdentityStatus;
use Erpify\Iam\Identity\Domain\Exception\InvalidIdentityTransition;
use Erpify\Iam\Identity\Domain\Exception\LastActiveAdministratorProtected;
use Erpify\Iam\Identity\Domain\Exception\SelfStatusChangeForbidden;
use Erpify\Iam\Identity\Domain\Exception\UserNotFound;
use Erpify\Organization\Membership\Application\ChangeMembership;
use Erpify\Organization\Membership\Domain\Entity\Membership;
use Erpify\Organization\Membership\Domain\Exception\InvalidMembershipTransition;
use Erpify\Organization\Membership\Domain\Exception\NotAMember;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Audit\Domain\ActorContext;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use Erpify\Tests\Unit\Iam\Session\Application\InMemorySessionRepository;
use Erpify\Tests\Unit\Organization\Membership\Application\InMemoryMembershipRepository;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\FixedActorContextFactory;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\RecordingAuditLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Suspending and reinstating are the organization's, on the membership: they leave the account and every other
 * organization alone. What takes an administrator away keeps one behind.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") one test per outcome of the two transitions
 * @SuppressWarnings("PHPMD.TooManyMethods") one test per outcome of the two transitions
 */
#[CoversClass(ChangeUserStatus::class)]
#[CoversClass(ChangeMembership::class)]
final class ChangeUserStatusTest extends TestCase
{
    private const string OTHER_ADMIN_ID = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a70';

    private const string GHOST_ADMIN_ID = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a71';

    private User $user;

    private InMemoryUserRepository $users;

    private InMemoryMembershipRepository $memberships;

    private InMemoryActiveAdministratorDirectory $directory;

    private RecordingEventBus $eventBus;

    private InMemorySessionRepository $sessions;

    private RecordingAuditLogger $audit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = UserMother::create();
        $this->users = new InMemoryUserRepository($this->user);
        $this->memberships = new InMemoryMembershipRepository();
        $this->directory = new InMemoryActiveAdministratorDirectory([
            UserMother::DEFAULT_ID => true,
            self::OTHER_ADMIN_ID => true,
        ]);
        $this->eventBus = new RecordingEventBus();
        $this->sessions = new InMemorySessionRepository();
        $this->audit = new RecordingAuditLogger();
    }

    public function testSuspendingClosesTheMembershipAndLeavesTheAccountAlone(): void
    {
        $membership = $this->member();
        $elsewhere = $this->memberships->join(UserMother::DEFAULT_ID, FixedTenantContext::OTHER_ORGANIZATION_ID);

        $this->useCase()->suspend(UserMother::DEFAULT_ID);

        $this->assertFalse($membership->standing()->isActive());
        $this->assertSame([Role::ADMIN], $membership->standing()->roles, 'the roles wait for the suspension to end');
        $this->assertTrue($elsewhere->standing()->isActive());
        $this->assertSame(IdentityStatus::ACTIVE, $this->user->status());
        $this->assertSame([], $this->users->saved);
        $this->assertSame(1, $this->memberships->saves);
        $this->assertCount(1, $this->eventBus->publishedEvents);
        $this->assertOnlyTheSessionsHeldHereEnded();
    }

    public function testReinstatingOpensTheMembershipAgain(): void
    {
        $membership = $this->suspendedMember();

        $this->useCase()->reinstate(UserMother::DEFAULT_ID);

        $this->assertTrue($membership->standing()->isActive());
        $this->assertSame(1, $this->memberships->saves);
        $this->assertCount(1, $this->eventBus->publishedEvents);
        $this->assertSame([], $this->sessions->revokeInCalls, 'nobody signs in while suspended');
        $this->assertSame(1, $this->directory->setLocksTaken, 'it hands authority back');
        $this->assertSame([UserMother::DEFAULT_ID], $this->users->forUpdateCalls);
    }

    /**
     * @param Closure(ChangeUserStatus, string): void $transition
     * @param array<string, bool>                     $administrators
     */
    #[DataProvider('provideTheLastActiveAdministratorCannotBeTakenAwayCases')]
    public function testTheLastActiveAdministratorCannotBeTakenAway(Closure $transition, array $administrators): void
    {
        $this->member();
        $this->directory = new InMemoryActiveAdministratorDirectory($administrators);

        try {
            $transition($this->useCase(), UserMother::DEFAULT_ID);
            $this->fail('Expected LastActiveAdministratorProtected.');
        } catch (LastActiveAdministratorProtected) {
            $this->assertNothingHappened();
        }
    }

    /**
     * A ghost, whose membership is still marked ADMIN while the account behind it is gone or out of service, must not
     * count: it would let the last real administrator go.
     *
     * @return iterable<string, array{Closure(ChangeUserStatus, string): void, array<string, bool>}>
     */
    public static function provideTheLastActiveAdministratorCannotBeTakenAwayCases(): iterable
    {
        $alone = [UserMother::DEFAULT_ID => true];
        $besideAGhost = [UserMother::DEFAULT_ID => true, self::GHOST_ADMIN_ID => false];

        yield 'suspended, alone' => [self::suspend(), $alone];
        yield 'suspended, beside a ghost' => [self::suspend(), $besideAGhost];
    }

    public function testSuspendingSomebodyOutsideTheActiveAdminSetIsNotRefusedAsTheLastAdministrator(): void
    {
        // No ACTIVE administrator exists at all — the only one carrying the role is a phantom — and the target is not
        // one either. Removing somebody the set never held cannot empty it, so refusing here would answer a plain
        // viewer with a conflict naming an invariant they are no part of.
        $membership = $this->member();
        $this->directory = new InMemoryActiveAdministratorDirectory([self::GHOST_ADMIN_ID => false]);

        $this->useCase()->suspend(UserMother::DEFAULT_ID);

        $this->assertFalse($membership->standing()->isActive());
        // The question is still put: this use case cannot know whether its target counts, and deciding that
        // here would take the directory's place as the sole authority on who does.
        $this->assertSame([UserMother::DEFAULT_ID], $this->directory->askedWithout);
    }

    /**
     * The account is judged by the row that is held and never by one read before.
     *
     * @param Closure(ChangeUserStatus, string): void $transition
     */
    #[DataProvider('provideAnAccountOutOfServiceIsJudgedByItsCommittedStateCases')]
    public function testAnAccountOutOfServiceIsJudgedByItsCommittedState(Closure $transition): void
    {
        $this->member();
        $user = $this->user;
        $this->users->onFindByIdForUpdate = static function () use ($user): void {
            UserMother::putOutOfService($user);
        };

        $this->expectException(InvalidIdentityTransition::class);

        try {
            $transition($this->useCase(), UserMother::DEFAULT_ID);
        } finally {
            $this->assertSame([], $this->users->saved);
            $this->assertSame(0, $this->memberships->saves);
            $this->assertSame([], $this->eventBus->publishedEvents);
            $this->assertSame([], $this->sessions->revokeAllCalls);
        }
    }

    /**
     * @return iterable<string, array{Closure(ChangeUserStatus, string): void}>
     */
    public static function provideAnAccountOutOfServiceIsJudgedByItsCommittedStateCases(): iterable
    {
        yield 'suspend' => [self::suspend()];
        yield 'reinstate' => [self::reinstate()];
    }

    public function testSuspendingSomebodyAlreadySuspendedIsAConflict(): void
    {
        $this->suspendedMember();

        $this->expectException(InvalidMembershipTransition::class);

        $this->useCase()->suspend(UserMother::DEFAULT_ID);
    }

    public function testReinstatingSomebodyWhoIsNotSuspendedIsAConflict(): void
    {
        $this->member();

        $this->expectException(InvalidMembershipTransition::class);

        $this->useCase()->reinstate(UserMother::DEFAULT_ID);
    }

    /**
     * @param Closure(ChangeUserStatus, string): void $transition
     */
    #[DataProvider('provideSomebodyWhoIsNoMemberHereCannotBeSuspendedNorReinstatedCases')]
    public function testSomebodyWhoIsNoMemberHereCannotBeSuspendedNorReinstated(Closure $transition): void
    {
        $this->memberships->join(UserMother::DEFAULT_ID, FixedTenantContext::OTHER_ORGANIZATION_ID);

        try {
            $transition($this->useCase(), UserMother::DEFAULT_ID);
            $this->fail('Expected NotAMember.');
        } catch (NotAMember) {
            $this->assertNothingHappened();
        }
    }

    /**
     * @return iterable<string, array{Closure(ChangeUserStatus, string): void}>
     */
    public static function provideSomebodyWhoIsNoMemberHereCannotBeSuspendedNorReinstatedCases(): iterable
    {
        yield 'suspend' => [self::suspend()];
        yield 'reinstate' => [self::reinstate()];
    }

    /**
     * @param Closure(ChangeUserStatus, string): void $transition
     */
    #[DataProvider('provideAnAccountOutOfServiceIsJudgedByItsCommittedStateCases')]
    public function testChangingTheStatusOfAMissingIdentityIsANotFound(Closure $transition): void
    {
        $this->users = new InMemoryUserRepository();

        $this->expectException(UserNotFound::class);

        $transition($this->useCase(), UserMother::DEFAULT_ID);
    }

    /**
     * Other administrators remain, so the last-admin guard would let this through: only the self-target refusal stands
     * between the request and the transition.
     *
     * @param Closure(ChangeUserStatus, string): void $transition
     */
    #[DataProvider('provideAnAdministratorCannotChangeTheirOwnStatusCases')]
    public function testAnAdministratorCannotChangeTheirOwnStatus(Closure $transition, string $targetId): void
    {
        $this->member();

        try {
            $transition($this->useCase(ActorContext::forUser(UserMother::DEFAULT_ID)), $targetId);
            $this->fail('Expected SelfStatusChangeForbidden.');
        } catch (SelfStatusChangeForbidden) {
            // refused before the transaction opens
        }

        $this->assertSame(0, $this->directory->setLocksTaken);
        $this->assertSame([], $this->users->forUpdateCalls);
        $this->assertNothingHappened();
    }

    /**
     * UserMother's id carries hex letters, so the upper-cased one is the same UUID in a different case.
     *
     * @return iterable<string, array{Closure(ChangeUserStatus, string): void, string}>
     */
    public static function provideAnAdministratorCannotChangeTheirOwnStatusCases(): iterable
    {
        foreach (self::provideAnAccountOutOfServiceIsJudgedByItsCommittedStateCases() as $name => [$transition]) {
            yield $name => [$transition, UserMother::DEFAULT_ID];
            yield $name . ', own id re-cased' => [$transition, \strtoupper(UserMother::DEFAULT_ID)];
        }
    }

    public function testAnAdministratorMaySuspendAnotherPerson(): void
    {
        $membership = $this->member();

        $this->useCase(ActorContext::forUser(self::OTHER_ADMIN_ID))->suspend(UserMother::DEFAULT_ID);

        $this->assertFalse($membership->standing()->isActive());
    }

    /**
     * @return Closure(ChangeUserStatus, string): void
     */
    private static function suspend(): Closure
    {
        return static fn (ChangeUserStatus $useCase, string $userId) => $useCase->suspend($userId);
    }

    /**
     * @return Closure(ChangeUserStatus, string): void
     */
    private static function reinstate(): Closure
    {
        return static fn (ChangeUserStatus $useCase, string $userId) => $useCase->reinstate($userId);
    }

    private function member(): Membership
    {
        return $this->memberships->join(UserMother::DEFAULT_ID, FixedTenantContext::ORGANIZATION_ID, Role::ADMIN);
    }

    private function suspendedMember(): Membership
    {
        $membership = $this->member();
        $membership->suspend();
        $membership->pullDomainEvents();

        return $membership;
    }

    private function assertNothingHappened(): void
    {
        $this->assertSame(IdentityStatus::ACTIVE, $this->user->status());
        $this->assertSame([], $this->user->pullDomainEvents());
        $this->assertSame([], $this->users->saved);
        $this->assertSame(0, $this->memberships->saves);
        $this->assertSame([], $this->eventBus->publishedEvents);
        $this->assertSame([], $this->audit->records);
        $this->assertSame([], $this->sessions->revokeAllCalls);
    }

    private function useCase(?ActorContext $actor = null): ChangeUserStatus
    {
        return new ChangeUserStatus(
            $this->users,
            new ChangeMembership($this->memberships, $this->eventBus, new FixedTenantContext()),
            $this->directory,
            SessionRevocations::bestEffort($this->sessions),
            $this->audit,
            new InlineTransactionManager(),
            new FixedActorContextFactory($actor ?? ActorContext::system()),
            new AdministrationLock(
                $this->directory,
                new FixedActorContextFactory($actor ?? ActorContext::system()),
            ),
        );
    }

    private function assertOnlyTheSessionsHeldHereEnded(): void
    {
        $ended = [[FixedTenantContext::ORGANIZATION_ID, UserMother::DEFAULT_ID]];
        $this->assertSame($ended, $this->sessions->revokeInCalls);
        $this->assertSame([], $this->sessions->revokeAllCalls, 'what an organization decides ends nothing elsewhere');
    }
}
