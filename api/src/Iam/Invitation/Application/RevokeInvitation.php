<?php

declare(strict_types=1);

namespace Erpify\Iam\Invitation\Application;

use Erpify\Iam\Invitation\Domain\Entity\Invitation;
use Erpify\Iam\Invitation\Domain\Exception\InvitationNotFound;
use Erpify\Iam\Invitation\Domain\Exception\RevocableInvitationNotFound;
use Erpify\Iam\Invitation\Domain\Repository\InvitationRepository;
use Erpify\Shared\Event\Domain\EventBus;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Tenancy\Application\TenantContext;
use Erpify\Shared\Uuid\Domain\Uuid;

/**
 * Takes a live invitation back (`SENT → REVOKED`): the delivered token stops working immediately (its next
 * presentation collapses to the opaque wall), the row leaves the register, and the address and the roles are gone from
 * it. Nothing else changes, because nobody existed or joined on account of it, and the address can be invited again.
 *
 * Both entry points reach the invitations of the organization in context and no other: to anybody else's the answer
 * is that there is none.
 *
 * Two entry points for the same act, because two callers name their target differently. The CLI holds the
 * invitation id it was handed; the console holds a row of the users register, which has the id the pending invitation
 * is shown by. {@see revokeForInvitedUser()} resolves it here, inside the context that owns `invited_user_id`.
 *
 * Both reads take the row lock, and that is not optional: an unlocked read hands a concurrent accept a lost update. The
 * entity loaded before that accept commits still says `SENT`, so {@see Invitation::revoke()}'s guard passes on stale
 * state and the `UPDATE` overwrites `ACCEPTED` with `REVOKED`, publishing a revocation of an invitation that was
 * honoured.
 */
final readonly class RevokeInvitation
{
    public function __construct(
        private InvitationRepository $invitations,
        private EventBus $eventBus,
        private TransactionManager $transactionManager,
        private RecordInvitationAudit $audit,
        private TenantContext $tenant,
    ) {
    }

    /**
     * @throws InvitationNotFound when the id resolves to no invitation of the organization in context
     */
    public function revoke(string $invitationId): void
    {
        Uuid::ensure($invitationId);

        $this->transactionManager->transactional(function () use ($invitationId): void {
            $this->pull(
                $this->invitations->findByIdForUpdate($this->tenant->organizationId(), $invitationId)
                    ?? throw new InvitationNotFound($invitationId),
            );
        });
    }

    /**
     * An accept that lands before the lock leaves nothing revocable, which is the 404 below — and the console reload
     * then shows the member, the true state and the responder's cue.
     *
     * @throws RevocableInvitationNotFound when no pending invitation is shown by that id
     */
    public function revokeForInvitedUser(string $userId): void
    {
        Uuid::ensure($userId);

        $this->transactionManager->transactional(function () use ($userId): void {
            $this->pull(
                $this->invitations->findSentByInvitedUserForUpdate($this->tenant->organizationId(), $userId)
                    ?? throw new RevocableInvitationNotFound($userId),
            );
        });
    }

    private function pull(Invitation $invitation): void
    {
        $invitation->revoke();

        $this->invitations->save($invitation);
        $this->audit->revoked($invitation);
        $this->eventBus->publish(...$invitation->pullDomainEvents());
    }
}
