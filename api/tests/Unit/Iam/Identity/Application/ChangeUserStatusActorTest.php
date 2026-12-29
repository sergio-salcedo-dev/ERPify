<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Closure;
use Erpify\Iam\Identity\Application\AdministrationLock;
use Erpify\Iam\Identity\Application\ChangeUserStatus;
use Erpify\Iam\Identity\Application\FulfilIdentityErasure;
use Erpify\Iam\Identity\Application\RevokeSessionsBestEffort;
use Erpify\Iam\Identity\Domain\Exception\AdministrationNoLongerHeld;
use Erpify\Iam\Session\Application\RevokeAllSessions;
use Erpify\Organization\Membership\Application\ChangeMembership;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Audit\Domain\ActorContext;
use Erpify\Shared\Audit\Domain\AuditLevel;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use Erpify\Tests\Unit\Iam\Session\Application\InMemorySessionRepository;
use Erpify\Tests\Unit\Iam\Session\Application\RecordingSessionSubjectLock;
use Erpify\Tests\Unit\Organization\Membership\Application\InMemoryMembershipRepository;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\FixedActorContextFactory;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\RecordingAuditLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * Who changes somebody's status: whether they may still do it once the organization is held, and what the trail keeps.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(ChangeUserStatus::class)]
#[CoversClass(AdministrationLock::class)]
final class ChangeUserStatusActorTest extends TestCase
{
    private const string ADMINISTRATOR_ID = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a70';

    private const string FORMER_ADMINISTRATOR_ID = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a71';

    private InMemoryUserRepository $users;

    private InMemoryMembershipRepository $memberships;

    private RecordingEventBus $eventBus;

    private InMemorySessionRepository $sessions;

    private RecordingAuditLogger $audit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->users = new InMemoryUserRepository(UserMother::create());
        $this->memberships = new InMemoryMembershipRepository();
        $this->eventBus = new RecordingEventBus();
        $this->sessions = new InMemorySessionRepository();
        $this->audit = new RecordingAuditLogger();
    }

    /**
     * @param Closure(ChangeUserStatus): void $act
     */
    #[DataProvider('provideTheTrailNamesTheActAndThePersonCases')]
    public function testTheTrailNamesTheActAndThePerson(Closure $act, string $action, bool $suspended): void
    {
        $this->seatThePerson($suspended);

        $act($this->useCase(self::ADMINISTRATOR_ID));

        $this->assertCount(1, $this->audit->records);
        $record = $this->audit->records[0];
        $this->assertSame($action, $record['action']);
        $this->assertSame(AuditLevel::SECURITY, $record['level']);
        $this->assertSame(FulfilIdentityErasure::SUBJECT_RESOURCE_TYPE, $record['resource']?->type);
        $this->assertSame(UserMother::DEFAULT_ID, $record['resource']->id);
        $this->assertSame([], $record['metadata']);
    }

    /**
     * The row commits with the act, so an act the trail cannot hold is not made.
     */
    public function testAnActTheTrailCannotHoldIsNotMade(): void
    {
        $this->seatThePerson(suspended: false);
        $this->audit->failOnLog = true;

        try {
            $this->useCase(self::ADMINISTRATOR_ID)->suspend(UserMother::DEFAULT_ID);
            $this->fail('Expected the failure of the trail.');
        } catch (RuntimeException) {
            $this->assertSame([], $this->sessions->revokeAllCalls, 'the act went on past its transaction');
        }
    }

    /**
     * The request was admitted while they administered the organization; the lock is where they are asked again.
     *
     * @param Closure(ChangeUserStatus): void $act
     */
    #[DataProvider('provideTheTrailNamesTheActAndThePersonCases')]
    public function testSomebodyWhoStoppedAdministeringMeanwhileChangesNobody(
        Closure $act,
        string $action,
        bool $suspended,
    ): void {
        $this->seatThePerson($suspended);

        try {
            $act($this->useCase(self::FORMER_ADMINISTRATOR_ID));
            $this->fail(\sprintf('Expected AdministrationNoLongerHeld and no %s.', $action));
        } catch (AdministrationNoLongerHeld) {
            $this->assertSame([], $this->users->forUpdateCalls);
            $this->assertSame([], $this->users->saved);
            $this->assertSame(0, $this->memberships->saves);
            $this->assertSame([], $this->eventBus->publishedEvents);
            $this->assertSame([], $this->audit->records);
            $this->assertSame([], $this->sessions->revokeAllCalls);
        }
    }

    /**
     * @return iterable<string, array{Closure(ChangeUserStatus): void, string, bool}>
     */
    public static function provideTheTrailNamesTheActAndThePersonCases(): iterable
    {
        yield 'suspend' => [
            static fn (ChangeUserStatus $useCase) => $useCase->suspend(UserMother::DEFAULT_ID),
            'USER_SUSPENDED',
            false,
        ];
        yield 'reinstate' => [
            static fn (ChangeUserStatus $useCase) => $useCase->reinstate(UserMother::DEFAULT_ID),
            'USER_REINSTATED',
            true,
        ];
        yield 'deactivate' => [
            static fn (ChangeUserStatus $useCase) => $useCase->deactivate(UserMother::DEFAULT_ID),
            'USER_DEACTIVATED',
            false,
        ];
    }

    private function seatThePerson(bool $suspended): void
    {
        $membership = $this->memberships->join(
            UserMother::DEFAULT_ID,
            FixedTenantContext::ORGANIZATION_ID,
            Role::ADMIN,
        );

        if ($suspended) {
            $membership->suspend();
            $membership->pullDomainEvents();
        }
    }

    private function useCase(string $actorId): ChangeUserStatus
    {
        $directory = new InMemoryActiveAdministratorDirectory([
            UserMother::DEFAULT_ID => true,
            self::ADMINISTRATOR_ID => true,
            self::FORMER_ADMINISTRATOR_ID => false,
        ]);
        $actor = new FixedActorContextFactory(ActorContext::forUser($actorId));

        return new ChangeUserStatus(
            $this->users,
            new ChangeMembership($this->memberships, $this->eventBus, new FixedTenantContext()),
            $directory,
            AccountActs::onAPersonOfNoOtherOrganization(),
            new RevokeSessionsBestEffort(
                new RevokeAllSessions(
                    $this->sessions,
                    new RecordingEventBus(),
                    new InlineTransactionManager(),
                    new FixedClock(SystemClock::now()),
                    new RecordingSessionSubjectLock(),
                ),
                new NullLogger(),
            ),
            $this->eventBus,
            $this->audit,
            new InlineTransactionManager(),
            $actor,
            new AdministrationLock($directory, $actor),
        );
    }
}
