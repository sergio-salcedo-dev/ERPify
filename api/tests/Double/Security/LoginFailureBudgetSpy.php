<?php

declare(strict_types=1);

namespace Erpify\Tests\Double\Security;

use Erpify\Iam\Identity\Infrastructure\Security\CanonicalLoginRateLimiter;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;

/**
 * Records the login budget left at the moment a `LoginFailureEvent` reaches it, which is below the throttle.
 *
 * It is a service of the test container, registered on the main firewall's dispatcher in `services_test.yaml`:
 * that dispatcher is compiled and accepts no listener added at runtime, and the budget is only observable
 * inside the request, because the services resetter empties the limiter's pool before the next one.
 */
final class LoginFailureBudgetSpy
{
    /**
     * Below the throttle's own priority, so the failure that spent a token is already counted when it runs.
     */
    public const int PRIORITY = -512;

    /**
     * @var list<array{remaining: int, limit: int}>
     */
    public array $seen = [];

    public function __construct(
        private readonly CanonicalLoginRateLimiter $limiter,
    ) {
    }

    public function __invoke(LoginFailureEvent $event): void
    {
        $budget = $this->limiter->peek($event->getRequest());

        $this->seen[] = ['remaining' => $budget->getRemainingTokens(), 'limit' => $budget->getLimit()];
    }
}
