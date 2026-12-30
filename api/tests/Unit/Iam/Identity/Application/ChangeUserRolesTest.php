<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Erpify\Iam\Identity\Application\AdministrationLock;
use Erpify\Iam\Identity\Application\ChangeUserRoles;
use Erpify\Iam\Identity\Application\FulfilIdentityErasure;
use Erpify\Iam\Identity\Application\RevokeSessionsBestEffort;
use Erpify\Iam\Identity\Domain\Exception\AdministrationNoLongerHeld;
use Erpify\Iam\Identity\Domain\Exception\LastActiveAdministratorProtected;
use Erpify\Iam\Identity\Domain\Exception\SelfRoleChangeForbidden;
use Erpify\Iam\Identity\Domain\Exception\UserNotFound;
use Erpify\Organization\Membership\Application\ChangeMembership;
use Erpify\Organization\Membership\Domain\Entity\Membership;
use Erpify\Organization\Membership\Domain\Exception\NotAMember;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Audit\Domain\ActorContext;
use Erpify\Shared\Audit\Domain\AuditLevel;
use Erpify\Shared\Audit\Domain\AuditResource;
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
 * The role-assignment use case diverges from its status-change sibling in two ways worth pinning: it asks the
 * {@see \Erpify\Iam\Identity\Domain\Repository\ActiveAdministratorDirectory} only when the change would demote
 * an active administrator, and it treats a redundant set as a no-op instead of a conflict. Both are observed
 * here through hand-written doubles — the directory records whether it was consulted at all, and the session
 * teardown is observed through a real {@see RevokeSessionsBestEffort} over an in-memory session store.
 *
 * The compliance row the change writes is pinned on four axes rather than one, because it is the evidence the
 * erasure refusal's premise rests on: that it is emitted with both role sets, that its metadata shape is
 * frozen key-for-key, and that neither a no-op nor a refused demotion fabricates one. Each is a distinct way
 * the row could regress, so the method count reflects the surface under test, not a class doing several jobs.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 * @SuppressWarnings("PHPMD.TooManyPublicMethods")
 */
#[CoversClass(ChangeUserRoles::class)]
#[CoversClass(ChangeMembership::class)]
final class ChangeUserRolesTest extends TestCase
{
    private const string OTHER_ADMIN_ID = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a70';

    private const array ONLY_ADMINISTRATOR = [UserMother::DEFAULT_ID => true];

    private const array ONE_OF_TWO_ADMINISTRATORS = [UserMother::DEFAULT_ID => true, self::OTHER_ADMIN_ID => true];

    private InMemoryUserRepository $users;

    private InMemoryMembershipRepository $memberships;

    private InMemoryActiveAdministratorDirectory $directory;

    private RecordingEventBus $eventBus;

    private InMemorySessionRepository $sessions;

    private RecordingAuditLogger $audit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->users = new InMemoryUserRepository(UserMother::create());
        $this->memberships = new InMemoryMembershipRepository();
        $this->directory = new InMemoryActiveAdministratorDirectory([]);
        $this->eventBus = new RecordingEventBus();
        $this->sessions = new InMemorySessionRepository();
        $this->audit = new RecordingAuditLogger();
    }

    public function testReplacingTheSetSavesPublishesAndRevokesSessions(): void
    {
        $membership = $this->member(Role::VIEWER);

        $this->useCase()->run(UserMother::DEFAULT_ID, Role::EDITOR, Role::MANAGER);

        $this->assertSame([Role::EDITOR, Role::MANAGER], $membership->standing()->roles);
        $this->assertSame(1, $this->memberships->saves);
        $this->assertCount(1, $this->eventBus->publishedEvents);
        $this->assertOnlyTheSessionsHeldHereEnded();
        $this->assertSame([], $this->users->saved, 'the account holds no role, so it is not written');
    }

    /**
     * The roles are what the person may do in one organization, so what they may do in another is out of reach.
     */
    public function testWhatThePersonMayDoInAnotherOrganizationIsLeftAsItWas(): void
    {
        $this->member(Role::VIEWER);
        $elsewhere = $this->memberships->join(
            UserMother::DEFAULT_ID,
            FixedTenantContext::OTHER_ORGANIZATION_ID,
            Role::MANAGER,
        );

        $this->useCase()->run(UserMother::DEFAULT_ID, Role::EDITOR);

        $this->assertSame([Role::MANAGER], $elsewhere->standing()->roles);
    }

    public function testEditingANonAdministratorNeverConsultsTheAdministratorDirectory(): void
    {
        $this->member(Role::VIEWER);

        $this->useCase()->run(UserMother::DEFAULT_ID, Role::EDITOR);

        $this->assertSame([], $this->directory->askedWithout);
    }

    public function testWideningTheSoleAdministratorsRolesIsAllowedAndSkipsTheGuard(): void
    {
        // The directory holds this user as the ONLY active administrator, so an unconditional guard would
        // refuse here. Keeping ADMIN removes nobody from the pool, so the question is never put.
        $membership = $this->member(Role::ADMIN);
        $this->directory = new InMemoryActiveAdministratorDirectory(self::ONLY_ADMINISTRATOR);

        $this->useCase()->run(UserMother::DEFAULT_ID, Role::ADMIN, Role::EDITOR);

        $this->assertSame([Role::ADMIN, Role::EDITOR], $membership->standing()->roles);
        $this->assertSame([], $this->directory->askedWithout);
    }

    /**
     * Somebody suspended here, or whose account is out of service, is in no pool of active administrators, so dropping
     * their `ADMIN` drains nothing.
     */
    #[DataProvider('provideDemotingAnAdministratorWhoCannotWorkSkipsTheGuardCases')]
    public function testDemotingAnAdministratorWhoCannotWorkSkipsTheGuard(bool $accountOutOfService): void
    {
        $membership = $this->member(Role::ADMIN);
        $user = UserMother::create();
        $accountOutOfService ? UserMother::putOutOfService($user) : $membership->suspend();
        $user->pullDomainEvents();
        $membership->pullDomainEvents();
        $this->users = new InMemoryUserRepository($user);

        $this->directory = new InMemoryActiveAdministratorDirectory(self::ONLY_ADMINISTRATOR);

        $this->useCase()->run(UserMother::DEFAULT_ID, Role::VIEWER);

        $this->assertSame([Role::VIEWER], $membership->standing()->roles);
        $this->assertSame([], $this->directory->askedWithout);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function provideDemotingAnAdministratorWhoCannotWorkSkipsTheGuardCases(): iterable
    {
        yield 'suspended in the organization' => [false];
        yield 'account out of service' => [true];
    }

    public function testDemotingTheLastActiveAdministratorIsRejectedWithoutMutatingSavingOrRevoking(): void
    {
        $membership = $this->member(Role::ADMIN);
        $this->directory = new InMemoryActiveAdministratorDirectory(self::ONLY_ADMINISTRATOR);

        try {
            $this->useCase()->run(UserMother::DEFAULT_ID, Role::EDITOR);
            $this->fail('Expected LastActiveAdministratorProtected.');
        } catch (LastActiveAdministratorProtected) {
            // rejected before any mutation, save, event or revoke
        }

        $this->assertSame([UserMother::DEFAULT_ID], $this->directory->askedWithout);
        $this->assertSame([Role::ADMIN], $membership->standing()->roles);
        $this->assertSame([], $membership->pullDomainEvents());
        $this->assertNothingHappened();
    }

    public function testAGrantLandingBeforeTheLockedReadReclassifiesTheChangeAsADemotion(): void
    {
        // The caller aimed at a set it read as [VIEWER]; ADMIN is granted before the locked re-read resolves,
        // so the change the use case is really about to make is a demotion — and must be judged as one.
        $membership = $this->member(Role::VIEWER);
        $this->users->onFindByIdForUpdate = static function () use ($membership): void {
            $membership->changeRoles(Role::ADMIN);
            $membership->pullDomainEvents();
        };
        $this->directory = new InMemoryActiveAdministratorDirectory(self::ONLY_ADMINISTRATOR);

        $this->expectException(LastActiveAdministratorProtected::class);

        $this->useCase()->run(UserMother::DEFAULT_ID, Role::EDITOR);
    }

    public function testTakingTheAdministrationAwayLeavesARoleGivenBeforeTheLockedRead(): void
    {
        $membership = $this->member(Role::ADMIN);
        $this->users->onFindByIdForUpdate = static function () use ($membership): void {
            $membership->changeRoles(Role::ADMIN, Role::AUDIT_READER);
            $membership->pullDomainEvents();
        };
        $this->directory = new InMemoryActiveAdministratorDirectory(self::ONE_OF_TWO_ADMINISTRATORS);

        $this->assertSame([Role::AUDIT_READER], $this->useCase()->demote(UserMother::DEFAULT_ID));
        $this->assertSame([Role::AUDIT_READER], $membership->standing()->roles);
        $this->assertOnlyTheSessionsHeldHereEnded();
    }

    public function testDemotingAnAdministratorWhileOthersRemainIsAllowed(): void
    {
        $membership = $this->member(Role::ADMIN);
        $this->directory = new InMemoryActiveAdministratorDirectory(self::ONE_OF_TWO_ADMINISTRATORS);

        $this->useCase()->run(UserMother::DEFAULT_ID, Role::EDITOR);

        $this->assertSame([Role::EDITOR], $membership->standing()->roles);
        $this->assertSame([UserMother::DEFAULT_ID], $this->directory->askedWithout);
    }

    public function testResendingTheSameSetInAnotherOrderChangesNothing(): void
    {
        $membership = $this->member(Role::MANAGER, Role::AUDIT_READER);

        $this->useCase()->run(UserMother::DEFAULT_ID, Role::AUDIT_READER, Role::MANAGER, Role::MANAGER);

        $this->assertSame([Role::MANAGER, Role::AUDIT_READER], $membership->standing()->roles);
        // The point of the short-circuit: a redundant save must not tear down live sessions, nor pad the trail
        // with a change that never happened.
        $this->assertNothingHappened();
    }

    public function testADemotionIsRecordedInTheComplianceTrailWithBothRoleSets(): void
    {
        $this->member(Role::ADMIN);
        $this->directory = new InMemoryActiveAdministratorDirectory(self::ONE_OF_TWO_ADMINISTRATORS);

        $this->useCase()->run(UserMother::DEFAULT_ID, Role::EDITOR);

        // Without this row a role change leaves no attributable evidence anywhere — the generic hook audits only
        // GET, and the event-store entry names no actor. The erasure refusal's whole premise is that this row exists.
        $this->assertCount(1, $this->audit->records);
        $this->assertSame('USER_ROLES_CHANGED', $this->audit->records[0]['action']);
        $this->assertSame(AuditLevel::SECURITY, $this->audit->records[0]['level']);

        $resource = $this->audit->records[0]['resource'];
        $this->assertInstanceOf(AuditResource::class, $resource);
        // The type the identity context declares as denoting a natural person, so the same anonymiser pass
        // that clears the subject's actor axis also clears this row's resource axis.
        $this->assertSame(FulfilIdentityErasure::SUBJECT_RESOURCE_TYPE, $resource->type);
        $this->assertSame(UserMother::DEFAULT_ID, $resource->id);
    }

    public function testTheMetadataContractIsFrozenKeyForKeyAndCarriesNoCredentialOrEmail(): void
    {
        $this->member(Role::VIEWER, Role::MANAGER);

        $this->useCase()->run(UserMother::DEFAULT_ID, Role::EDITOR, Role::AUDIT_READER);

        // One assertion over the WHOLE array: the exact keys, in canonical order, with canonical (sorted,
        // deduped) values, are the contract. A later rename, an extra key, or an unsorted set fails here rather
        // than silently producing a trail nobody can query the same way twice.
        $this->assertCount(1, $this->audit->records);
        $this->assertSame(
            ['previous_roles' => ['MANAGER', 'VIEWER'], 'new_roles' => ['AUDIT_READER', 'EDITOR']],
            $this->audit->records[0]['metadata'],
        );
    }

    public function testChangingTheRolesOfAMissingIdentityIsANotFound(): void
    {
        $this->users = new InMemoryUserRepository();

        $this->expectException(UserNotFound::class);

        $this->useCase()->run(UserMother::DEFAULT_ID, Role::EDITOR);
    }

    /**
     * Somebody whose invitation was withdrawn is still one of the organization's people and holds no membership, so
     * there is nothing to give a role to; and a membership of another organization is not this one's to change.
     */
    public function testChangingTheRolesOfSomebodyWhoIsNoMemberHereIsRefused(): void
    {
        $this->memberships->join(UserMother::DEFAULT_ID, FixedTenantContext::OTHER_ORGANIZATION_ID, Role::VIEWER);

        try {
            $this->useCase()->run(UserMother::DEFAULT_ID, Role::EDITOR);
            $this->fail('Expected NotAMember.');
        } catch (NotAMember) {
            $this->assertNothingHappened();
        }
    }

    /**
     * The request was admitted while they administered the organization; the lock is where they are asked again.
     */
    public function testSomebodyWhoStoppedAdministeringMeanwhileChangesNobodysRoles(): void
    {
        $membership = $this->member(Role::VIEWER);
        $this->directory = new InMemoryActiveAdministratorDirectory(self::ONLY_ADMINISTRATOR);

        try {
            $this->useCase(ActorContext::forUser(self::OTHER_ADMIN_ID))->run(UserMother::DEFAULT_ID, Role::ADMIN);
            $this->fail('Expected AdministrationNoLongerHeld.');
        } catch (AdministrationNoLongerHeld) {
            $this->assertSame([], $this->users->forUpdateCalls);
            $this->assertSame([Role::VIEWER], $membership->standing()->roles);
            $this->assertNothingHappened();
        }
    }

    /**
     * @param list<Role> $roles
     */
    #[DataProvider('provideAnAdministratorCannotChangeTheirOwnRolesCases')]
    public function testAnAdministratorCannotChangeTheirOwnRoles(string $targetId, array $roles): void
    {
        $membership = $this->member(Role::ADMIN);
        $this->directory = new InMemoryActiveAdministratorDirectory(self::ONE_OF_TWO_ADMINISTRATORS);

        try {
            $this->useCase(ActorContext::forUser(UserMother::DEFAULT_ID))->run($targetId, ...$roles);
            $this->fail('Expected SelfRoleChangeForbidden.');
        } catch (SelfRoleChangeForbidden) {
            // refused before the transaction opens
        }

        // Nothing is touched: no lock (set or row), no write, no event, no compliance row, no teardown.
        $this->assertSame(0, $this->directory->setLocksTaken);
        $this->assertSame([], $this->users->forUpdateCalls);
        $this->assertSame([Role::ADMIN], $membership->standing()->roles);
        $this->assertNothingHappened();
    }

    /**
     * @return iterable<string, array{string, list<Role>}>
     */
    public static function provideAnAdministratorCannotChangeTheirOwnRolesCases(): iterable
    {
        // A demotion, a widening and a redundant re-send: the refusal is about WHO is targeted, never about
        // what the set would do, so the one shape the administrator invariant allows is refused too.
        yield 'demotion' => [UserMother::DEFAULT_ID, [Role::EDITOR]];
        yield 'widening' => [UserMother::DEFAULT_ID, [Role::ADMIN, Role::EDITOR]];
        yield 'redundant re-send' => [UserMother::DEFAULT_ID, [Role::ADMIN]];
        // UserMother's id carries hex letters, so upper-casing it is the same UUID in a different case.
        yield 'own id re-cased' => [\strtoupper(UserMother::DEFAULT_ID), [Role::EDITOR]];
    }

    public function testAnAdministratorMayChangeAnotherPersonsRoles(): void
    {
        $membership = $this->member(Role::VIEWER);
        $this->directory = new InMemoryActiveAdministratorDirectory([self::OTHER_ADMIN_ID => true]);

        $this->useCase(ActorContext::forUser(self::OTHER_ADMIN_ID))->run(UserMother::DEFAULT_ID, Role::EDITOR);

        $this->assertSame([Role::EDITOR], $membership->standing()->roles);
    }

    private function member(Role ...$roles): Membership
    {
        return $this->memberships->join(UserMother::DEFAULT_ID, FixedTenantContext::ORGANIZATION_ID, ...$roles);
    }

    private function assertNothingHappened(): void
    {
        $this->assertSame(0, $this->memberships->saves);
        $this->assertSame([], $this->eventBus->publishedEvents);
        $this->assertSame([], $this->audit->records);
        $this->assertSame([], $this->sessions->revokeAllCalls);
    }

    private function useCase(?ActorContext $actor = null): ChangeUserRoles
    {
        return new ChangeUserRoles(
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
