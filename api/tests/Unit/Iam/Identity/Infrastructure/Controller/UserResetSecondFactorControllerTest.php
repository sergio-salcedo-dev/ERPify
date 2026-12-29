<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Infrastructure\Controller;

use Erpify\Iam\Identity\Application\ProveActorPassword;
use Erpify\Iam\Identity\Application\ResetSecondFactor;
use Erpify\Iam\Identity\Domain\Exception\InvalidCurrentPassword;
use Erpify\Iam\Identity\Domain\Exception\UserNotFound;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Identity\Infrastructure\Controller\UserResetSecondFactorController;
use Erpify\Iam\Identity\Infrastructure\Http\ResetSecondFactorRequest;
use Erpify\Iam\Identity\Infrastructure\Security\CurrentPasswordProofThrottle;
use Erpify\Iam\Identity\Infrastructure\Security\PasswordHasher;
use Erpify\Iam\Identity\Infrastructure\Security\SecurityUser;
use Erpify\Shared\ErrorContract\Domain\Exception\RateLimitExceeded;
use Erpify\Tests\Unit\Iam\Identity\Application\InMemoryUserRepository;
use Erpify\Tests\Unit\Iam\Identity\Application\ListedOrganizationPeople;
use Erpify\Tests\Unit\Iam\Identity\Application\SecondStepDoubles;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactory;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * What it costs to reset somebody's second factor, asserted where the cost is assembled: the real caller proof and the
 * real limiter over in-memory storage. The property is ORDER — budget, then proof, then the reset — and the reset use
 * case is deliberately left UNCONSTRUCTED, as `UserEraseControllerTest` leaves the erasure: an object whose
 * properties were never initialised fails loudly (`Error`) the moment anything calls it, so a refusal that comes back
 * as the proof's own exception is evidence that nothing downstream ran — the self-target check and the id's
 * validation included, which is what keeps the route from being an oracle to a caller who has not proved anything.
 *
 * Only the failure paths are driven; the reset itself and the 204 are the functional lane's.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the price of weaving the real proof (hasher, limiter, use case
 * doubles) rather than mocking it, for the reason the sibling controller tests state
 */
#[CoversClass(UserResetSecondFactorController::class)]
#[CoversClass(ResetSecondFactorRequest::class)]
final class UserResetSecondFactorControllerTest extends TestCase
{
    private const string PASSWORD = 'the-current-password';

    private const string TARGET_ID = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5d';

    #[Test]
    public function aWrongPasswordRefusesBeforeTheResetIsReached(): void
    {
        $controller = $this->controller($this->limiter(5));

        $this->expectException(InvalidCurrentPassword::class);

        $controller($this->caller(), self::TARGET_ID, new ResetSecondFactorRequest('not-it'));
    }

    #[Test]
    public function aMalformedOrSelfTargetIsRefusedOnTheProofAndNeverOnTheTarget(): void
    {
        $controller = $this->controller($this->limiter(5));
        $request = new ResetSecondFactorRequest('not-it', confirmLockedFactor: true);
        $answers = [];

        // The use case, which owns the id check and the self-target refusal, is never reached: had it been, the
        // uninitialised instance would have raised an Error rather than the proof's refusal.
        foreach (['not-a-uuid', UserMother::DEFAULT_ID] as $target) {
            try {
                $controller($this->caller(), $target, $request);
                $answers[$target] = 'reached';
            } catch (InvalidCurrentPassword $invalidCurrentPassword) {
                $answers[$target] = $invalidCurrentPassword->type();
            }
        }

        $this->assertSame(
            ['not-a-uuid' => 'invalid-current-password', UserMother::DEFAULT_ID => 'invalid-current-password'],
            $answers,
        );
    }

    #[Test]
    public function somebodyWhoIsNotOneOfTheOrganizationsPeopleIsNotFoundOnceTheProofHolds(): void
    {
        $this->expectException(UserNotFound::class);

        $controller = $this->controller($this->limiter(5));
        $controller($this->caller(), self::TARGET_ID, new ResetSecondFactorRequest(self::PASSWORD));
    }

    #[Test]
    public function aSpentBudgetRefusesBeforeThePasswordIsEvenChecked(): void
    {
        $controller = $this->controller($this->limiter(1));

        try {
            $controller($this->caller(), self::TARGET_ID, new ResetSecondFactorRequest('spends-the-only-token'));
        } catch (InvalidCurrentPassword) {
            // The budget is spent by the attempt, not by its outcome — which is what leaves none for below.
        }

        // With the CORRECT password: only a refusal on the budget keeps this from reaching the reset.
        $this->expectException(RateLimitExceeded::class);

        $controller($this->caller(), self::TARGET_ID, new ResetSecondFactorRequest(self::PASSWORD));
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

    private function controller(RateLimiterFactory $limiter): UserResetSecondFactorController
    {
        $users = new InMemoryUserRepository();
        $users->seeded[] = UserMother::create(password: HashedPassword::fromHash(self::PASSWORD));

        return new UserResetSecondFactorController(
            (new ReflectionClass(ResetSecondFactor::class))->newInstanceWithoutConstructor(),
            new ListedOrganizationPeople(),
            new ProveActorPassword($users, SecondStepDoubles::proveCurrentPassword()),
            new PasswordHasher(new PasswordHasherFactory([SecurityUser::class => ['algorithm' => 'plaintext']])),
            new CurrentPasswordProofThrottle($limiter, new RequestStack()),
        );
    }
}
