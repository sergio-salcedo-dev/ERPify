<?php

declare(strict_types=1);

namespace Erpify\Iam\Session\Application;

use Erpify\Iam\Session\Domain\Event\AllSessionsRevoked;
use Erpify\Iam\Session\Domain\Repository\SessionRepository;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Event\Domain\EventBus;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Uuid\Domain\Uuid;

/**
 * Bulk-revokes every active session of a user — the "force re-login everywhere" capability the password-reset
 * flow consumes to invalidate all sessions after a credential change. A directed UPDATE plus a single
 * {@see AllSessionsRevoked}, committed together — and the event only when the UPDATE flipped a row, because
 * it states that sessions were revoked: an identity with none active records nothing, and the call is still
 * a success.
 *
 * The identity is held first, through {@see SessionSubjectLock}, as a login holds it: the best-effort callers
 * revoke after their own commit, so an erasure of the same person can land in between, and the event would then
 * append the erased person's id after the erasure rewrote the business log. Held first, the erasure waits for this
 * to commit and rewrites what it wrote; arriving second, this finds no identity and has nothing left to revoke.
 *
 * **Two callers run it INSIDE their own transaction**: the administrative second-factor reset
 * (`Iam\Identity\Application\ResetSecondFactor`), which already holds the identity's row `FOR UPDATE` and then the
 * factor's, and the operator taking an account back (`SecureAccount`, beside it), which holds the identity's and then
 * the recovery secret's. This unit of work then nests (a savepoint), the subject hold re-reads a row the caller's
 * transaction already owns, the session rows are locked last, and the UPDATE and the event commit or roll back with
 * the caller. A failure here is therefore the caller's failure, never swallowed.
 */
final readonly class RevokeAllSessions
{
    public function __construct(
        private SessionRepository $sessions,
        private EventBus $eventBus,
        private TransactionManager $transactionManager,
        private Clock $clock,
        private SessionSubjectLock $subjectLock,
    ) {
    }

    public function revoke(string $userId): void
    {
        Uuid::ensure($userId);

        $this->transactionManager->transactional(function () use ($userId): void {
            if (!$this->subjectLock->holdsLive($userId)) {
                return;
            }

            // Ordered first, so this UPDATE acquires the user's active rows in the id order the two "revoke the
            // others" paths lock them in, rather than in whatever order the scan meets them — which is the
            // cycle a suspension racing the suspended user's own "sign out my other devices" would close.
            $this->sessions->lockActiveForUser($userId);

            if (0 === $this->sessions->revokeAllForUser($userId)) {
                return;
            }

            $this->eventBus->publish(new AllSessionsRevoked($userId, occurredOn: $this->clock->now()));
        });
    }
}
