<?php

declare(strict_types=1);

namespace Erpify\Backoffice\Audit\Infrastructure\Security;

use Erpify\Shared\ErrorContract\Domain\Exception\RateLimitExceeded;
use Erpify\Shared\ErrorContract\Infrastructure\Http\RateLimitSnapshot;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * One identity's budget of audit exports, spent at the controller edge before anything is read. Each export walks up
 * to the largest file twice on a worker thread and a database connection of its own.
 *
 * The key is an HMAC of the case-folded id: the limiter keeps its keys in a cache pool no erasure reaches.
 */
final readonly class AuditExportThrottle
{
    public function __construct(
        #[Autowire(service: 'limiter.audit_export_per_identity')]
        private RateLimiterFactoryInterface $perIdentityLimiter,
        #[Autowire(param: 'kernel.secret')]
        private string $secret,
    ) {
    }

    /**
     * @throws RateLimitExceeded when the identity's budget is spent for the window
     */
    public function spend(string $userId, Request $request): void
    {
        $key = \hash_hmac('sha256', 'audit.export:' . \strtolower($userId), $this->secret);
        $snapshot = RateLimitSnapshot::of($this->perIdentityLimiter->create($key)->consume(), $key);

        if ($snapshot->accepted) {
            return;
        }

        $snapshot->stampOn($request);

        throw $snapshot->refusal();
    }
}
