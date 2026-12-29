<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Iam\Identity\Infrastructure\Controller\UserAvatarDeleteController;
use Erpify\Iam\Identity\Infrastructure\Controller\UserAvatarGetController;
use Erpify\Iam\Identity\Infrastructure\Controller\UserAvatarPutController;
use Erpify\Iam\Identity\Infrastructure\Security\UserAvatarVoter;
use Erpify\Tests\Support\ApiSourceFiles;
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
 * A refusal has an order of its own: the caller's budget is spent before `AvatarOwnerOnly` is raised, because raising
 * it is what writes the `security` row of the refusal, and a row written ahead of the budget is one a session could
 * write without limit. Nothing else under `src` may raise it, since a raiser that spent nothing would reopen that.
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
    public function thePutBudgetsARefusalElseLooksTheUserUpThenSpendsTheBudgetThenReadsTheBodyThenWrites(): void
    {
        $this->assertCallsInOrder(
            UserAvatarPutController::class,
            [
                'actorContext->current()->isUser(',
                'imageRequestThrottle->ensureWithinWriteBudget(',
                'new AvatarOwnerOnly(',
                'userFinder->find(',
                'imageRequestThrottle->ensureWithinWriteBudget(',
                'imageRequestBodyReader->read(',
                'userAvatarSetter->set(',
            ],
        );
    }

    #[Test]
    public function theDeleteBudgetsARefusalElseLooksTheUserUpThenSpendsTheBudgetThenRemoves(): void
    {
        $this->assertCallsInOrder(
            UserAvatarDeleteController::class,
            [
                'actorContext->current()->isUser(',
                'imageRequestThrottle->ensureWithinWriteBudget(',
                'new AvatarOwnerOnly(',
                'userFinder->find(',
                'imageRequestThrottle->ensureWithinWriteBudget(',
                'userAvatarRemover->remove(',
            ],
        );
    }

    #[Test]
    public function theReadSpendsItsBudgetThenAsksIfTheUserIsIncludedThenReadsTheImageThroughTheHeldId(): void
    {
        $this->assertCallsInOrder(
            UserAvatarGetController::class,
            [
                'imageRequestThrottle->ensureWithinReadBudget(',
                'people->ensureIncludes(',
                'userFinder->find(',
                'getAvatarImageId(',
                'canonicalImageFinder->findOfNobody(',
            ],
        );
    }

    /**
     * The refusal is recorded by a listener on the exception, so every raiser must have spent the budget first; the
     * two write actions do, and the order tests above hold them to it.
     */
    #[Test]
    public function onlyTheTwoWriteActionsRaiseTheOwnerOnlyRefusal(): void
    {
        $root = ApiSourceFiles::root();
        $raisers = [];

        foreach (ApiSourceFiles::phpFiles($root) as $file) {
            if (\str_contains((string) \file_get_contents($file->getPathname()), 'new AvatarOwnerOnly(')) {
                $raisers[] = \substr($file->getPathname(), \strlen($root) + 1);
            }
        }

        \sort($raisers);
        $this->assertSame(
            [
                'Iam/Identity/Infrastructure/Controller/UserAvatarDeleteController.php',
                'Iam/Identity/Infrastructure/Controller/UserAvatarPutController.php',
            ],
            $raisers,
        );
    }

    /**
     * The checker over a planted body: a read ahead of the budget, a missing call, and a call listed twice that
     * appears once, are each refused.
     */
    #[Test]
    public function aBodyReadAheadOfTheBudgetOrAMissingCallIsReported(): void
    {
        $calls = ['find(', 'spend(', 'read('];

        $this->assertSame([], $this->orderProblems('x', '$a->find(1); $b->spend(); $c->read($r);', $calls));
        $this->assertNotSame([], $this->orderProblems('x', '$a->find(1); $c->read($r); $b->spend();', $calls));
        $this->assertNotSame([], $this->orderProblems('x', '$a->find(1); $c->read($r);', $calls));

        $twice = ['spend(', 'find(', 'spend('];
        $this->assertSame([], $this->orderProblems('x', '$b->spend(); $a->find(1); $b->spend();', $twice));
        $this->assertNotSame([], $this->orderProblems('x', '$a->find(1); $b->spend();', $twice));
        $this->assertNotSame([], $this->orderProblems('x', '$b->spend(); $a->find(1);', $twice));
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
        $from = 0;

        // Each call is looked for after the one before it, so a call the order names twice must appear twice.
        foreach ($calls as $call) {
            $at = \strpos($body, $call, $from);

            if (false === $at) {
                $problems[] = \str_contains($body, $call)
                    ? \sprintf('%s calls %s before an earlier step of the order', $subject, $call)
                    : \sprintf('%s never calls %s', $subject, $call);

                continue;
            }

            $from = $at + \strlen($call);
        }

        return $problems;
    }
}
