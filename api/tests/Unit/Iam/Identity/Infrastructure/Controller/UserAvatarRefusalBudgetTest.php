<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Infrastructure\Controller;

use Erpify\Iam\Identity\Application\UserAvatarRemover;
use Erpify\Iam\Identity\Application\UserAvatarSetter;
use Erpify\Iam\Identity\Application\UserFinder;
use Erpify\Iam\Identity\Domain\Exception\AvatarOwnerOnly;
use Erpify\Iam\Identity\Infrastructure\Controller\UserAvatarDeleteController;
use Erpify\Iam\Identity\Infrastructure\Controller\UserAvatarPutController;
use Erpify\Shared\Audit\Domain\ActorContext;
use Erpify\Shared\ErrorContract\Domain\Exception\RateLimitExceeded;
use Erpify\Shared\Http\Infrastructure\Responder\ResponderInterface;
use Erpify\Shared\Images\Infrastructure\Http\ImageRequestBodyReader;
use Erpify\Shared\Images\Infrastructure\Http\ImageRequestThrottle;
use Erpify\Tests\Support\ResourceResponderBuilder;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\FixedActorContextFactory;
use Erpify\Tests\Unit\Shared\Images\Infrastructure\Http\ImageThrottles;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\HttpFoundation\Request;
use Throwable;

/**
 * The refusals of one window, counted on the write actions themselves over a real throttle: each
 * `AvatarOwnerOnly` is raised only after a token of the caller's write budget on the route was spent, so a window
 * admits as many refusals — and as many of the `security` rows the exception is recorded as — as the budget, and
 * the next is the throttle's `RateLimitExceeded`, which nothing records.
 *
 * Every collaborator a refusal has no business reaching is an instance built WITHOUT its constructor, so a refusal
 * that looked the target up, read the body or wrote anything would fail on an uninitialised property rather than
 * pass unnoticed.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(UserAvatarPutController::class)]
#[CoversClass(UserAvatarDeleteController::class)]
final class UserAvatarRefusalBudgetTest extends TestCase
{
    private const string CALLER = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a66';

    private const int BUDGET = 3;

    /**
     * @param 'DELETE'|'PUT' $method
     */
    #[Test]
    #[DataProvider('provideAWindowAdmitsAsManyRefusalsAsTheWriteBudgetCases')]
    public function aWindowAdmitsAsManyRefusalsAsTheWriteBudget(
        string $method,
        string $target,
    ): void {
        $refuse = $this->writeAimedAt($method, $target);

        for ($attempt = 1; $attempt <= self::BUDGET; ++$attempt) {
            $this->assertInstanceOf(AvatarOwnerOnly::class, $refuse(), 'refusal ' . $attempt . ' is inside the budget');
        }

        $this->assertInstanceOf(RateLimitExceeded::class, $refuse(), "the refusal over budget is the throttle's");
        $this->assertInstanceOf(RateLimitExceeded::class, $refuse(), 'and stays so for the window');
    }

    /**
     * @return iterable<string, array{'DELETE'|'PUT', string}>
     */
    public static function provideAWindowAdmitsAsManyRefusalsAsTheWriteBudgetCases(): iterable
    {
        foreach (['PUT', 'DELETE'] as $method) {
            yield $method . ' on another identity' => [$method, '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5f'];

            yield $method . ' on a malformed id' => [$method, 'not-a-uuid'];
        }
    }

    /**
     * @param 'DELETE'|'PUT' $method
     *
     * @return callable(): ?Throwable what one more write aimed at the target raises
     */
    private function writeAimedAt(string $method, string $target): callable
    {
        $actors = new FixedActorContextFactory(ActorContext::forUser(self::CALLER));
        $request = new Request();
        $throttle = ImageThrottles::withBudgets(
            self::BUDGET,
            1_000,
            'PUT' === $method ? 'backoffice_user_avatar_set' : 'backoffice_user_avatar_remove',
            self::CALLER,
            $request,
        );

        $write = 'PUT' === $method
            ? fn (): mixed => $this->put($actors, $throttle)($target, $request)
            : fn (): mixed => $this->delete($actors, $throttle)($target);

        return static function () use ($write): ?Throwable {
            try {
                $write();
            } catch (Throwable $throwable) {
                return $throwable;
            }

            return null;
        };
    }

    private function put(FixedActorContextFactory $actors, ImageRequestThrottle $throttle): UserAvatarPutController
    {
        return new UserAvatarPutController(
            $actors,
            $this->unreached(UserFinder::class),
            $throttle,
            $this->unreached(ImageRequestBodyReader::class),
            $this->unreached(UserAvatarSetter::class),
            ResourceResponderBuilder::bare(),
        );
    }

    private function delete(
        FixedActorContextFactory $actors,
        ImageRequestThrottle $throttle,
    ): UserAvatarDeleteController {
        $responder = $this->createMock(ResponderInterface::class);
        $responder->expects($this->never())->method('respond');

        return new UserAvatarDeleteController(
            $actors,
            $this->unreached(UserFinder::class),
            $throttle,
            $this->unreached(UserAvatarRemover::class),
            $responder,
        );
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function unreached(string $class): object
    {
        return (new ReflectionClass($class))->newInstanceWithoutConstructor();
    }
}
