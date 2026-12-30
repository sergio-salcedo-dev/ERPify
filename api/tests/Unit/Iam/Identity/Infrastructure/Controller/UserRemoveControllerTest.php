<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Infrastructure\Controller;

use Erpify\Iam\Identity\Application\IrreversibleActLimits;
use Erpify\Iam\Identity\Application\ProveActorPassword;
use Erpify\Iam\Identity\Application\RemoveFromOrganization;
use Erpify\Iam\Identity\Domain\Exception\InvalidCurrentPassword;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Identity\Infrastructure\Controller\UserRemoveController;
use Erpify\Iam\Identity\Infrastructure\Http\RemoveFromOrganizationRequest;
use Erpify\Iam\Identity\Infrastructure\Security\CurrentPasswordProofThrottle;
use Erpify\Iam\Identity\Infrastructure\Security\PasswordHasher;
use Erpify\Iam\Identity\Infrastructure\Security\SecurityUser;
use Erpify\Shared\ErrorContract\Domain\Exception\RateLimitExceeded;
use Erpify\Tests\Double\Http\RecordingTimeLimit;
use Erpify\Tests\Unit\Iam\Identity\Application\InMemoryUserRepository;
use Erpify\Tests\Unit\Iam\Identity\Application\SecondStepDoubles;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use Error;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactory;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * What it costs to remove somebody, asserted where the cost is assembled: the real credential proof and the real
 * limiter over in-memory storage. The use case is left unconstructed, so anything that reached it would fail as an
 * `Error`; a refusal that comes back as the proof's own exception is evidence that nothing downstream ran.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the real proof is woven rather than mocked
 */
#[CoversClass(UserRemoveController::class)]
final class UserRemoveControllerTest extends TestCase
{
    private const string PASSWORD = 'the-current-password';

    private const string TARGET_ID = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5d';

    private RecordingTimeLimit $timeLimit;

    #[Override]
    protected function setUp(): void
    {
        $this->timeLimit = new RecordingTimeLimit();
    }

    #[Test]
    public function aWrongPasswordRefusesBeforeTheRemovalIsReached(): void
    {
        $controller = $this->controller($this->limiter(5));

        $this->expectException(InvalidCurrentPassword::class);

        $controller($this->caller(), self::TARGET_ID, new RemoveFromOrganizationRequest('not-it'));
    }

    #[Test]
    public function aMalformedTargetIdIsRefusedOnTheProofAndNeverAsAnInvalidId(): void
    {
        $controller = $this->controller($this->limiter(5));

        // Were the id checked first, this caller would learn what is and is not a well-formed target without
        // proving anything. The use case is where that check lives, and it is never reached.
        $this->expectException(InvalidCurrentPassword::class);

        $controller($this->caller(), 'not-a-uuid', new RemoveFromOrganizationRequest('not-it'));
    }

    #[Test]
    public function aSpentBudgetRefusesBeforeThePasswordIsEvenChecked(): void
    {
        $controller = $this->controller($this->limiter(1));

        try {
            $controller($this->caller(), self::TARGET_ID, new RemoveFromOrganizationRequest('spends-the-only-token'));
        } catch (InvalidCurrentPassword) {
            // The budget is spent by the attempt, not by its outcome — which is what leaves none for below.
        }

        // With the CORRECT password: only a refusal on the budget keeps this from reaching the removal.
        $this->expectException(RateLimitExceeded::class);

        $controller($this->caller(), self::TARGET_ID, new RemoveFromOrganizationRequest(self::PASSWORD));
    }

    /** Past what PHP gives a request by default nobody would answer, and the act is what has to give up first. */
    #[Test]
    public function theActIsGivenItsTimeOnceTheCallerIsProven(): void
    {
        $controller = $this->controller($this->limiter(5));

        try {
            $controller($this->caller(), self::TARGET_ID, new RemoveFromOrganizationRequest('not-it'));
        } catch (InvalidCurrentPassword) {
            $this->assertSame([], $this->timeLimit->armed());
        }

        try {
            $controller($this->caller(), self::TARGET_ID, new RemoveFromOrganizationRequest(self::PASSWORD));
        } catch (Error) {
            // The act has no collaborators here, so it fails at its first step.
        }

        $this->assertSame([30], $this->timeLimit->armed());
        $this->assertGreaterThan(
            IrreversibleActLimits::WHOLE_MILLISECONDS,
            1_000 * \array_sum($this->timeLimit->armed()),
        );
    }

    private function caller(): SecurityUser
    {
        return new SecurityUser(UserMother::create(password: HashedPassword::fromHash(self::PASSWORD)));
    }

    private function limiter(int $budget): RateLimiterFactory
    {
        return new RateLimiterFactory(
            ['id' => 'per_identity', 'policy' => 'sliding_window', 'limit' => $budget, 'interval' => '15 minutes'],
            new InMemoryStorage(),
        );
    }

    private function controller(RateLimiterFactory $limiter): UserRemoveController
    {
        $users = new InMemoryUserRepository();
        $users->seeded[] = UserMother::create(password: HashedPassword::fromHash(self::PASSWORD));

        return new UserRemoveController(
            (new ReflectionClass(RemoveFromOrganization::class))->newInstanceWithoutConstructor(),
            new ProveActorPassword($users, SecondStepDoubles::proveCurrentPassword()),
            new PasswordHasher(new PasswordHasherFactory([SecurityUser::class => ['algorithm' => 'plaintext']])),
            new CurrentPasswordProofThrottle($limiter, new RequestStack()),
            $this->timeLimit,
        );
    }
}
