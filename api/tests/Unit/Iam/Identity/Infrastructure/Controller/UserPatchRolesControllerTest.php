<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Infrastructure\Controller;

use Erpify\Iam\Identity\Application\AdministrationLock;
use Erpify\Iam\Identity\Application\ChangeUserRoles;
use Erpify\Iam\Identity\Application\ProveActorPassword;
use Erpify\Iam\Identity\Application\RevokeSessionsBestEffort;
use Erpify\Iam\Identity\Domain\Exception\InvalidCurrentPassword;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Identity\Infrastructure\Controller\UserPatchRolesController;
use Erpify\Iam\Identity\Infrastructure\Http\ChangeUserRolesRequest;
use Erpify\Iam\Identity\Infrastructure\Http\UserResourceMapper;
use Erpify\Iam\Identity\Infrastructure\Security\CurrentPasswordProofThrottle;
use Erpify\Iam\Identity\Infrastructure\Security\PasswordHasher;
use Erpify\Iam\Identity\Infrastructure\Security\SecurityUser;
use Erpify\Iam\Session\Application\RevokeAllSessions;
use Erpify\Organization\Membership\Application\ChangeMembership;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Audit\Domain\ActorContext;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\ErrorContract\Domain\Exception\RateLimitExceeded;
use Erpify\Shared\Http\Infrastructure\Responder\ResourceResponder;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Unit\Iam\Identity\Application\InlineTransactionManager;
use Erpify\Tests\Unit\Iam\Identity\Application\InMemoryActiveAdministratorDirectory;
use Erpify\Tests\Unit\Iam\Identity\Application\InMemoryTotpFactorRepository;
use Erpify\Tests\Unit\Iam\Identity\Application\InMemoryUserRepository;
use Erpify\Tests\Unit\Iam\Identity\Application\ListedOrganizationPeople;
use Erpify\Tests\Unit\Iam\Identity\Application\RecordingEventBus;
use Erpify\Tests\Unit\Iam\Identity\Application\SecondStepDoubles;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use Erpify\Tests\Unit\Iam\Invitation\Infrastructure\Http\RecordingAuthorizationChecker;
use Erpify\Tests\Unit\Iam\Session\Application\InMemorySessionRepository;
use Erpify\Tests\Unit\Iam\Session\Application\RecordingSessionSubjectLock;
use Erpify\Tests\Unit\Organization\Membership\Application\InMemoryMembershipRepository;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\FixedActorContextFactory;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\RecordingAuditLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionClass;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactory;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * What it costs to change somebody's roles, asserted where the cost is assembled: the real use case, the real
 * credential proof and the real limiter over in-memory storage. The properties are about ORDER between
 * collaborators — permission, then budget, then proof, then the write — so a double that answered on a schedule
 * of its own would make each of them a property of the double.
 *
 * Only the failure paths are driven: the success response needs the serializer, which these properties do not,
 * and the wired success is the functional test's.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the price of weaving the real endpoint rather than mocking
 * it, for the reason the sibling recovery-secret controller tests state
 */
#[CoversClass(UserPatchRolesController::class)]
final class UserPatchRolesControllerTest extends TestCase
{
    private const string PASSWORD = 'the-current-password';

    private const string TARGET_ID = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5d';

    private InMemoryMembershipRepository $memberships;

    protected function setUp(): void
    {
        parent::setUp();
        $this->memberships = new InMemoryMembershipRepository();
        $this->memberships->join(self::TARGET_ID, FixedTenantContext::ORGANIZATION_ID, Role::VIEWER);
        SystemClock::set(FixedClock::at('2026-11-05T12:00:00+00:00'));
    }

    #[Test]
    public function aWrongPasswordRefusesAndLeavesTheRolesAlone(): void
    {
        $users = $this->users();
        $controller = $this->controller($users, new RecordingAuthorizationChecker(granted: true), $this->limiter(5));

        try {
            $controller($this->caller(), self::TARGET_ID, new ChangeUserRolesRequest([Role::ADMIN->value], 'not-it'));
            $this->fail('A wrong current password must be refused.');
        } catch (InvalidCurrentPassword) {
            $this->assertNothingWasWritten($users, 'a role change was written for a caller who failed the proof');
        }
    }

    #[Test]
    public function aSpentBudgetRefusesBeforeTheUseCaseRunsAtAll(): void
    {
        $users = $this->users();
        $controller = $this->controller($users, new RecordingAuthorizationChecker(granted: true), $this->limiter(1));

        try {
            $controller(
                $this->caller(),
                self::TARGET_ID,
                new ChangeUserRolesRequest([Role::EDITOR->value], 'spends-it'),
            );
        } catch (InvalidCurrentPassword) {
            // The budget is spent by the attempt, not by its outcome — which is what leaves none for below.
        }

        $this->expectException(RateLimitExceeded::class);

        try {
            $controller(
                $this->caller(),
                self::TARGET_ID,
                new ChangeUserRolesRequest([Role::EDITOR->value], self::PASSWORD),
            );
        } finally {
            $this->assertNothingWasWritten($users, 'the roles changed while the caller was over budget');
        }
    }

    #[Test]
    #[\PHPUnit\Framework\Attributes\DoesNotPerformAssertions]
    public function aCallerRefusedTheDelegationPermissionSpendsNoBudget(): void
    {
        $limiter = $this->limiter(1);
        $controller = $this->controller($this->users(), new RecordingAuthorizationChecker(granted: false), $limiter);

        try {
            $controller(
                $this->caller(),
                self::TARGET_ID,
                new ChangeUserRolesRequest([Role::ADMIN->value], self::PASSWORD),
            );
            $this->fail('A caller without users.grantAdmin must be refused.');
        } catch (AccessDeniedException) {
            // Refused on permission, ahead of the proof.
        }

        // The bucket's only token is still there: spending it now does not throw.
        $this->throttle($limiter)->ensureWithinBudget(UserMother::DEFAULT_ID);
    }

    private function assertNothingWasWritten(InMemoryUserRepository $users, string $message): void
    {
        $this->assertSame([], $users->saved, $message);
        $this->assertSame(0, $this->memberships->saves, $message);
    }

    private function caller(): SecurityUser
    {
        return new SecurityUser(UserMother::create(password: HashedPassword::fromHash(self::PASSWORD)));
    }

    private function users(): InMemoryUserRepository
    {
        // The preset is what the use case locks and writes (the target); the actor is only READ by the proof.
        $users = new InMemoryUserRepository(
            UserMother::create(id: self::TARGET_ID, email: 'target@erpify.test'),
        );
        $users->seeded[] = UserMother::create(password: HashedPassword::fromHash(self::PASSWORD));

        return $users;
    }

    private function limiter(int $budget): RateLimiterFactory
    {
        return new RateLimiterFactory(
            ['id' => 'per_identity', 'policy' => 'sliding_window', 'limit' => $budget, 'interval' => '15 minutes'],
            new InMemoryStorage(),
        );
    }

    private function throttle(RateLimiterFactory $limiter): CurrentPasswordProofThrottle
    {
        return new CurrentPasswordProofThrottle($limiter, new RequestStack());
    }

    private function controller(
        InMemoryUserRepository $users,
        RecordingAuthorizationChecker $authorization,
        RateLimiterFactory $limiter,
    ): UserPatchRolesController {
        $sessions = new InMemorySessionRepository();
        $revoke = new RevokeSessionsBestEffort(
            new RevokeAllSessions(
                $sessions,
                new RecordingEventBus(),
                new InlineTransactionManager(),
                new FixedClock(SystemClock::now()),
                new RecordingSessionSubjectLock(),
            ),
            new NullLogger(),
        );

        return new UserPatchRolesController(
            new ChangeUserRoles(
                $users,
                new ChangeMembership($this->memberships, new RecordingEventBus(), new FixedTenantContext()),
                new InMemoryActiveAdministratorDirectory([]),
                $revoke,
                new RecordingAuditLogger(),
                new InlineTransactionManager(),
                new FixedActorContextFactory(ActorContext::system()),
                new AdministrationLock(
                    new InMemoryActiveAdministratorDirectory([]),
                    new FixedActorContextFactory(ActorContext::system()),
                ),
            ),
            new ListedOrganizationPeople(self::TARGET_ID),
            new ProveActorPassword($users, SecondStepDoubles::proveCurrentPassword()),
            new PasswordHasher(new PasswordHasherFactory([SecurityUser::class => ['algorithm' => 'plaintext']])),
            $this->throttle($limiter),
            new UserResourceMapper(new InMemoryTotpFactorRepository()),
            // Never reached on the paths driven here: each one throws before a response is built.
            (new ReflectionClass(ResourceResponder::class))->newInstanceWithoutConstructor(),
            $authorization,
        );
    }
}
