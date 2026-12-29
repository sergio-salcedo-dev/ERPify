<?php

declare(strict_types=1);

namespace Erpify\Iam\Invitation\Infrastructure\Security;

use Erpify\Shared\ErrorContract\Infrastructure\Http\RateLimitSnapshot;
use Erpify\Shared\Token\Domain\SelectorBudgetKey;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Per-selector budget over the invitation-accept surface: how often one link is acted upon. It decides nothing by
 * itself: a refusal said out loud would confirm the selector exists, so the caller says it only to whoever holds the
 * whole link, and answers anybody else as a dead one. Telling them apart takes comparing the secret past the budget
 * too, so it is no cap on guessing that secret: its 256 random bits are what stops a guess. Shares the
 * `token_action_per_selector` limiter with the reset completion and the recovery-secret redemption — three surfaces on
 * one namespace, which selectors being UUIDs is what keeps collision-free.
 *
 * The key is folded through {@see SelectorBudgetKey} rather than used raw, and that is not tidiness: a
 * selector is a UUID, the column it selects is a Postgres-native `uuid` comparing case-insensitively, and
 * `Uuid::isValid()` accepts either case — so a raw key gave one row thousands of buckets and the limit
 * silently stopped being a limit. Measured and fixed on all three surfaces at once.
 */
final readonly class InvitationAcceptThrottle
{
    public function __construct(
        #[Autowire(service: 'limiter.token_action_per_selector')]
        private RateLimiterFactoryInterface $perSelectorLimiter,
    ) {
    }

    public function spend(string $tokenSelector): RateLimitSnapshot
    {
        $key = SelectorBudgetKey::of($tokenSelector);

        return RateLimitSnapshot::of($this->perSelectorLimiter->create($key)->consume(), $key);
    }
}
