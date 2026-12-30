<?php

declare(strict_types=1);

namespace Erpify\Iam\Session\Application;

use Erpify\Iam\Session\Domain\Repository\SessionRepository;
use Erpify\Shared\Uuid\Domain\Uuid;

/**
 * Hard-deletes every session row of a user — the published seam a GDPR identity erasure consumes to leave no
 * residual session PII (`ip`/`device`/`user_id`) behind a subject that no longer exists. The sibling
 * {@see RevokeAllSessions} soft-revokes (keeps the row) and emits an `AllSessionsRevoked` event; this one
 * deletes and emits nothing — a purged subject needs no "revoked" signal, and session observability
 * lives in PII-free events, so the row is disposable. It runs directed through the repository, so when the
 * caller wraps it in a transaction (the erasure does) the DELETE joins that unit of work and rolls back with it.
 */
final readonly class PurgeUserSessions
{
    public function __construct(
        private SessionRepository $sessions,
    ) {
    }

    /**
     * @param string|null $organizationId the one organization whose sessions go, instead of every one's
     */
    public function purge(string $userId, ?string $organizationId = null): int
    {
        Uuid::ensure($userId);

        // The active rows are the ones a concurrent revocation contends for, so they are taken first in the id
        // order every such revocation uses; the DELETE then meets only rows this transaction already holds or
        // that no revocation reaches. The lock needs the caller's transaction, which the erasure provides.
        $this->sessions->lockActiveForUser($userId, $organizationId);

        return $this->sessions->deleteAllForUser($userId, $organizationId);
    }

    /**
     * Holds every active one, whichever organization it is in, until the caller's transaction ends. For a caller that
     * purges one organization's and then the rest: a revocation takes them organization by organization, in order, and
     * would otherwise meet this one coming the other way.
     */
    public function hold(string $userId): void
    {
        Uuid::ensure($userId);

        $this->sessions->lockActiveForUser($userId);
    }
}
