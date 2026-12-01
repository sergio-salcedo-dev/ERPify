<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Iam\Identity\Infrastructure\Controller\UserAvatarDeleteController;
use Erpify\Iam\Identity\Infrastructure\Controller\UserAvatarGetController;
use Erpify\Iam\Identity\Infrastructure\Controller\UserAvatarPutController;
use Erpify\Iam\Identity\Infrastructure\Security\UserAvatarVoter;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The order of an avatar write is the contract, and nothing but convention keeps it
 * (`PRODUCTION_SECURITY_CHECKLIST.md` §7, image item twelve (c)): authentication is the firewall's, and inside the
 * action the owner check comes first — on the unvalidated id, so a stranger learns nothing about whether the target
 * exists — then the id's syntax and the user's existence, then the identity's budget, and only then the body is read.
 * A route that read the body first would spend its budget after the cost, and one that looked the user up first would
 * answer 404 to a caller who may not write at all.
 *
 * The read route holds its decision in an attribute instead: the voter runs before the action, so the budget and every
 * lookup come after a grant. Read from each action's own source, call by call: it proves the calls appear in that
 * order in the method, never that every path takes them, nor that a helper reached through another class keeps it.
 *
 * @internal
 */
#[CoversNothing]
final class UserAvatarControllerOrderTest extends TestCase
{
    #[Test]
    public function theRoutesAreTheNamedOnesOnTheUsersOwnResource(): void
    {
        $expected = [
            UserAvatarPutController::class => ['backoffice_user_avatar_set', ['PUT']],
            UserAvatarDeleteController::class => ['backoffice_user_avatar_remove', ['DELETE']],
            UserAvatarGetController::class => ['backoffice_user_avatar_get', ['GET']],
        ];

        foreach ($expected as $controller => [$name, $methods]) {
            $routes = (new ReflectionClass($controller))->getAttributes(Route::class);
            $this->assertCount(1, $routes, $controller);
            $route = $routes[0]->newInstance();
            $this->assertSame($name, $route->name, $controller);
            $this->assertSame('/backoffice/users/{id}/avatar', $route->path, $controller);
            $this->assertSame($methods, $route->methods, $controller);
        }
    }

    #[Test]
    public function aWriteIsGrantedNoPermissionBecauseTheOwnerCheckIsTheRule(): void
    {
        foreach ([UserAvatarPutController::class, UserAvatarDeleteController::class] as $controller) {
            $this->assertSame([], (new ReflectionClass($controller))->getAttributes(IsGranted::class), $controller);
        }
    }

    #[Test]
    public function theReadIsGrantedByTheOwnerVoterOnTheRouteId(): void
    {
        $granted = (new ReflectionClass(UserAvatarGetController::class))->getAttributes(IsGranted::class);

        $this->assertCount(1, $granted);
        $attribute = $granted[0]->newInstance();
        $this->assertSame(UserAvatarVoter::READ, $attribute->attribute);
        $this->assertSame('id', $attribute->subject);
    }

    #[Test]
    public function thePutChecksTheOwnerThenLooksTheUserUpThenSpendsTheBudgetThenReadsTheBodyThenWrites(): void
    {
        $this->assertCallsInOrder(
            UserAvatarPutController::class,
            [
                'actorContext->current()->isUser(',
                'userFinder->find(',
                'imageRequestThrottle->ensureWithinWriteBudget(',
                'imageRequestBodyReader->read(',
                'userAvatarSetter->set(',
            ],
        );
    }

    #[Test]
    public function theDeleteChecksTheOwnerThenLooksTheUserUpThenSpendsTheBudgetThenRemoves(): void
    {
        $this->assertCallsInOrder(
            UserAvatarDeleteController::class,
            [
                'actorContext->current()->isUser(',
                'userFinder->find(',
                'imageRequestThrottle->ensureWithinWriteBudget(',
                'userAvatarRemover->remove(',
            ],
        );
    }

    #[Test]
    public function theReadSpendsItsBudgetThenLooksTheUserUpThenReadsTheImageThroughTheHeldId(): void
    {
        $this->assertCallsInOrder(
            UserAvatarGetController::class,
            [
                'imageRequestThrottle->ensureWithinReadBudget(',
                'userFinder->find(',
                'getAvatarImageId(',
                'canonicalImageFinder->find(',
            ],
        );
    }

    /**
     * The checker over a planted body: a read ahead of the budget, and a missing call, are both refused.
     */
    #[Test]
    public function aBodyReadAheadOfTheBudgetOrAMissingCallIsReported(): void
    {
        $calls = ['find(', 'spend(', 'read('];

        $this->assertSame([], $this->orderProblems('x', '$a->find(1); $b->spend(); $c->read($r);', $calls));
        $this->assertNotSame([], $this->orderProblems('x', '$a->find(1); $c->read($r); $b->spend();', $calls));
        $this->assertNotSame([], $this->orderProblems('x', '$a->find(1); $c->read($r);', $calls));
    }

    /**
     * @param class-string $controller
     * @param list<string> $calls
     */
    private function assertCallsInOrder(string $controller, array $calls): void
    {
        $method = new ReflectionMethod($controller, '__invoke');
        $lines = \file((string) $method->getFileName());
        $this->assertIsArray($lines);
        $start = $method->getStartLine() - 1;
        $body = \implode('', \array_slice($lines, $start, $method->getEndLine() - $start));

        $this->assertSame([], $this->orderProblems($controller, $body, $calls));
    }

    /**
     * @param list<string> $calls
     *
     * @return list<string>
     */
    private function orderProblems(string $subject, string $body, array $calls): array
    {
        $problems = [];
        $previous = -1;

        foreach ($calls as $call) {
            $at = \strpos($body, $call);

            if (false === $at) {
                $problems[] = \sprintf('%s never calls %s', $subject, $call);

                continue;
            }

            if ($at < $previous) {
                $problems[] = \sprintf('%s calls %s before an earlier step of the order', $subject, $call);
            }

            $previous = \max($previous, $at);
        }

        return $problems;
    }
}
