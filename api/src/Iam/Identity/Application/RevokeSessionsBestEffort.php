<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Session\Application\RevokeAllSessions;
use Erpify\Iam\Session\Application\RevokeOrganizationSessions;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Eager, defence-in-depth session teardown after a change that already committed: it never lets its failure surface.
 *
 * A credential change ends every session the person has ({@see revoke()}), and the native `refreshUser` path would
 * de-authenticate them anyway. What one organization decides about its member ends the sessions they hold there
 * ({@see revokeInOrganization()}), and every request reads the membership again. So neither is the only barrier, and
 * swallowing a failure (logged for ops) keeps a session-store outage from stranding the change.
 *
 * The subject id is deliberately absent from the log context. This report goes to the always-on
 * `observability` channel, so it is emitted on every occurrence rather than discarded — and a log line is a
 * sink no erasure path reaches, with a size bound but no TTL and no declared owner of its deletion. The request's
 * correlation id already ties the entry to the caller for as long as the request trail exists, which is the
 * same trade {@see \Erpify\Iam\Identity\Infrastructure\Security\ReauthenticateDeviceBestEffort} states.
 */
final readonly class RevokeSessionsBestEffort
{
    public function __construct(
        private RevokeAllSessions $revokeAllSessions,
        private RevokeOrganizationSessions $revokeOrganizationSessions,
        private LoggerInterface $logger,
    ) {
    }

    public function revoke(string $userId): void
    {
        $this->attempt(fn () => $this->revokeAllSessions->revoke($userId));
    }

    /** The sessions the person holds in the organization in context, and no other. */
    public function revokeInOrganization(string $userId): void
    {
        $this->attempt(fn () => $this->revokeOrganizationSessions->revoke($userId));
    }

    /**
     * @param callable(): void $revocation
     */
    private function attempt(callable $revocation): void
    {
        try {
            $revocation();
        } catch (Throwable $throwable) {
            $this->logger->warning(
                'The change committed; eager session revoke skipped (revoke failed).',
                ['exception' => $throwable],
            );
        }
    }
}
