<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Erpify\Iam\Identity\Application\AdministrationLock;
use Erpify\Iam\Identity\Application\ChangeUserRoles;
use Erpify\Iam\Identity\Application\ChangeUserStatus;
use Erpify\Iam\Identity\Application\RevokeSessionsBestEffort;
use Erpify\Iam\Session\Application\RevokeAllSessions;
use Erpify\Organization\Membership\Application\ChangeMembership;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Audit\Domain\ActorContext;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use Erpify\Tests\Unit\Iam\Session\Application\InMemorySessionRepository;
use Erpify\Tests\Unit\Iam\Session\Application\RecordingSessionSubjectLock;
use Erpify\Tests\Unit\Organization\Membership\Application\InMemoryMembershipRepository;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\FixedActorContextFactory;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\RecordingAuditLogger;
use Erpify\Tests\Unit\Shared\Persistence\Double\LockOrderJournal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The order in which the write-side transitions of a person acquire their locks, kept apart from the behaviour tests of
 * either use case because it is one claim about all of them and a failure has to say so: the organization, then the
 * account, then the membership.
 *
 * What is asserted is a POSITION, not a call. The organization's lock taken after another orders nothing that has not
 * already happened, so a test that only checked it was reached would pass over the single arrangement it exists to
 * forbid.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(ChangeUserRoles::class)]
#[CoversClass(ChangeUserStatus::class)]
final class AdministratorSetLockOrderTest extends TestCase
{
    private const string OTHER_ADMIN_ID = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a70';

    private LockOrderJournal $journal;

    private InMemoryUserRepository $users;

    private InMemoryMembershipRepository $memberships;

    private InMemoryActiveAdministratorDirectory $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->journal = new LockOrderJournal();
        $this->users = new InMemoryUserRepository(UserMother::create());
        $this->users->lockOrderJournal = $this->journal;
        $this->memberships = new InMemoryMembershipRepository();
        $this->memberships->join(UserMother::DEFAULT_ID, FixedTenantContext::ORGANIZATION_ID, Role::VIEWER);
        $this->memberships->lockOrderJournal = $this->journal;
        $this->directory = new InMemoryActiveAdministratorDirectory([self::OTHER_ADMIN_ID => true]);
        $this->directory->lockOrderJournal = $this->journal;
    }

    #[Test]
    public function changingRolesTakesTheOrganizationThenTheAccountThenTheMembership(): void
    {
        $this->changeRoles(Role::EDITOR);

        $this->assertSame(
            [LockOrderJournal::ORGANIZATION, LockOrderJournal::IDENTITY_USER, LockOrderJournal::MEMBERSHIP],
            $this->journal->crossTableOrder(),
        );
    }

    #[Test]
    public function suspendingTakesTheOrganizationThenTheAccountThenTheMembership(): void
    {
        $this->changeStatus()->suspend(UserMother::DEFAULT_ID);

        $this->assertSame(
            [LockOrderJournal::ORGANIZATION, LockOrderJournal::IDENTITY_USER, LockOrderJournal::MEMBERSHIP],
            $this->journal->crossTableOrder(),
        );
    }

    #[Test]
    public function deactivatingTakesTheOrganizationThenTheAccount(): void
    {
        $this->changeStatus()->deactivate(UserMother::DEFAULT_ID);

        $this->assertSame(
            [LockOrderJournal::ORGANIZATION, LockOrderJournal::IDENTITY_USER],
            $this->journal->crossTableOrder(),
        );
    }

    #[Test]
    public function reinstatingTakesTheOrganizationThenTheAccountThenTheMembership(): void
    {
        \array_first($this->memberships->saved)?->suspend();

        $this->changeStatus()->reinstate(UserMother::DEFAULT_ID);

        $this->assertSame(
            [LockOrderJournal::ORGANIZATION, LockOrderJournal::IDENTITY_USER, LockOrderJournal::MEMBERSHIP],
            $this->journal->crossTableOrder(),
        );
    }

    /**
     * A role change that alters nothing returns before the guard runs. Exempting this branch is not an option: nobody
     * can know they are on it until the account and the membership are already locked, so the exemption would put them
     * first on every path, including the ones that go on to need the order.
     */
    #[Test]
    public function theOrganizationIsHeldEvenWhenNothingGoesOnToAskTheGuardItsQuestion(): void
    {
        $this->changeRoles(Role::VIEWER);

        $this->assertSame(1, $this->directory->setLocksTaken);
        $this->assertSame(LockOrderJournal::ORGANIZATION, $this->journal->crossTableOrder()[0] ?? null);
        $this->assertSame(
            [],
            $this->directory->askedWithout,
            'the guard ran after all, so the lock could have ridden on it and this proves nothing',
        );
    }

    private function changeRoles(Role ...$roles): void
    {
        (new ChangeUserRoles(
            $this->users,
            new ChangeMembership($this->memberships, new RecordingEventBus(), new FixedTenantContext()),
            $this->directory,
            $this->revokeSessions(),
            new RecordingAuditLogger(),
            new InlineTransactionManager(),
            new FixedActorContextFactory(ActorContext::system()),
            $this->administrationLock(),
        ))->run(UserMother::DEFAULT_ID, ...$roles);
    }

    private function changeStatus(): ChangeUserStatus
    {
        return new ChangeUserStatus(
            $this->users,
            new ChangeMembership($this->memberships, new RecordingEventBus(), new FixedTenantContext()),
            $this->directory,
            AccountActs::onAPersonOfNoOtherOrganization(),
            $this->revokeSessions(),
            new RecordingEventBus(),
            new RecordingAuditLogger(),
            new InlineTransactionManager(),
            new FixedActorContextFactory(ActorContext::system()),
            $this->administrationLock(),
        );
    }

    private function administrationLock(): AdministrationLock
    {
        return new AdministrationLock($this->directory, new FixedActorContextFactory(ActorContext::system()));
    }

    private function revokeSessions(): RevokeSessionsBestEffort
    {
        return new RevokeSessionsBestEffort(
            new RevokeAllSessions(
                new InMemorySessionRepository(),
                new RecordingEventBus(),
                new InlineTransactionManager(),
                new FixedClock(SystemClock::now()),
                new RecordingSessionSubjectLock(),
            ),
            new NullLogger(),
        );
    }
}
