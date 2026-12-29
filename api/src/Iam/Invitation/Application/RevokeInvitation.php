<?php

declare(strict_types=1);

namespace Erpify\Iam\Invitation\Application;

use Erpify\Iam\Identity\Application\RecordInvitationAudit;
use Erpify\Iam\Identity\Domain\Exception\UserNotFound;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Iam\Invitation\Domain\Entity\Invitation;
use Erpify\Iam\Invitation\Domain\Exception\InvitationNotFound;
use Erpify\Iam\Invitation\Domain\Exception\RevocableInvitationNotFound;
use Erpify\Iam\Invitation\Domain\Repository\InvitationRepository;
use Erpify\Organization\Membership\Application\PurgeUserMembership;
use Erpify\Shared\Event\Domain\EventBus;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Tenancy\Application\TenantContext;
use Erpify\Shared\Uuid\Domain\Uuid;

/**
 * Revokes a live invitation (`SENT → REVOKED`), withdraws the identity it provisioned (`INVITED → REVOKED`) and
 * removes the membership it granted: the previously delivered token stops working immediately (its next
 * presentation collapses to the opaque wall), the register stops showing a person as pending who can never
 * activate, and the organization stops counting as a member somebody who never joined. One transaction,
 * save-then-publish on the outbox — the shape {@see AcceptInvitation} already uses for the other terminal
 * transition of the same pair, and the counterpart of the one {@see SendInvitation} onboards in.
 *
 * Withdrawing the identity is not bookkeeping. Without it the invitation dies alone and `identity_user` keeps
 * a row at `INVITED` carrying the roles that were being granted — including `ADMIN`, which is the invitation a
 * revocation is most likely to be pulling — for as long as the installation lives. Deleting the row instead
 * was rejected: the invitation already put this id in the reproducible log, so a hard delete would strand
 * references whose erasure has a declared owner. The membership has no such reason to stay: it is a pure link,
 * and it states a belonging that never came to be.
 *
 * Both entry points reach the invitations of the organization in context and no other: to anybody else's the answer
 * is that there is none.
 *
 * Two entry points for the same act, because two callers name their target differently. The CLI holds the
 * invitation id it just listed; the console holds a row of the users register, which knows the person and not
 * the delivery record — so {@see revokeForInvitedUser()} resolves the invitations here, inside the context
 * that owns `invited_user_id`, rather than surfacing an invitation id through the Identity-owned read model.
 *
 * Each revocation records who pulled the person's invitation back through {@see RecordInvitationAudit}, in the
 * same transaction and after the identity is withdrawn, once per call rather than once per invitation.
 */
final readonly class RevokeInvitation
{
    public function __construct(
        private InvitationRepository $invitations,
        private UserRepository $users,
        private PurgeUserMembership $purgeMembership,
        private EventBus $eventBus,
        private TransactionManager $transactionManager,
        private RecordInvitationAudit $audit,
        private TenantContext $tenant,
    ) {
    }

    /**
     * The read takes the row lock for the same reason {@see revokeForInvitedUser()}'s does, and it is not
     * optional here either: an unlocked read hands a concurrent accept a lost update. The entity loaded before
     * that accept commits still says `SENT`, so {@see Invitation::revoke()}'s guard passes on stale state and
     * the `UPDATE` — carrying no `WHERE status` and no optimistic version — overwrites `ACCEPTED` with
     * `REVOKED`, publishing a revocation of an invitation that was honoured. The identity's own locked read
     * then finds it `ACTIVE` and leaves it alone, so the pair disagrees and the caller is told it succeeded.
     *
     * @throws InvitationNotFound when the id resolves to no invitation of the organization in context
     * @throws UserNotFound       when the invitation names an identity that no longer exists — a desync no
     *                            write path produces, surfaced rather than swallowed
     */
    public function revoke(string $invitationId): void
    {
        Uuid::ensure($invitationId);

        $this->transactionManager->transactional(function () use ($invitationId): void {
            $invitation = $this->invitations->findByIdForUpdate($this->tenant->organizationId(), $invitationId)
                ?? throw new InvitationNotFound($invitationId);

            $this->pull($invitation->invitedUserId(), $invitation);
            $this->audit->revoked($invitation->invitedUserId());
        });
    }

    /**
     * Revokes EVERY still-live invitation addressed to a user, in one transaction. All-or-nothing, so a
     * failure on the n-th rolls the earlier revocations back and publishes nothing; a responder is never told
     * "revoked" over a partially-pulled set.
     *
     * More than one is defensive rather than expected: no write path produces it. `SendInvitation` mints a
     * fresh identity per invite and `identity_user.email` is unique, while `ResendInvitation` re-tokenises the
     * same row in place. The loop exists because the schema admits what the code does not — `invited_user_id`
     * carries a plain index and no uniqueness — and under incident response, refusing on more than one would be
     * the worst answer available: it would leave the extra tokens live.
     *
     * The read takes the row locks, so an invitee accepting concurrently drops out of the set instead of
     * raising an invalid transition that would abandon the rest. An accept that lands before the lock leaves
     * nothing revocable, which is the 404 below — and the console reload then shows `ACTIVE`, the true state
     * and the responder's cue.
     *
     * @throws RevocableInvitationNotFound when the user has no `SENT` invitation left to pull
     * @throws UserNotFound                when the invitations name an identity that no longer exists
     */
    public function revokeForInvitedUser(string $userId): void
    {
        Uuid::ensure($userId);

        $this->transactionManager->transactional(function () use ($userId): void {
            $invitations = $this->invitations->findSentByInvitedUserForUpdate(
                $this->tenant->organizationId(),
                $userId,
            );

            if ([] === $invitations) {
                throw new RevocableInvitationNotFound($userId);
            }

            $this->pull($userId, ...$invitations);
            $this->audit->revoked($userId);
        });
    }

    /**
     * Revokes the locked invitations, withdraws the identity and removes the membership they granted. The identity
     * goes once per call and never once per invitation: the transition is guarded `INVITED → REVOKED`, so a second
     * application would raise an invalid transition and abort a revocation that had already succeeded.
     *
     * An identity that is not `INVITED` is left alone rather than refused, and that is the whole point: the
     * invitations are pulled so a responder is never left holding a live token, and throwing here would hand back
     * exactly that outcome. A `SENT` invitation whose identity has already moved on — withdrawn by an earlier
     * revocation, or activated by an accept that beat this call — would otherwise be unrevocable **by any
     * route**, because every attempt would abort the whole transaction on the identity's guard. The same check
     * is what keeps an active person's membership: it goes only with an identity this call withdraws. And only the
     * organization that created the identity withdraws it: one that invited somebody who was already here takes back
     * its link and nothing else.
     *
     * The identity is locked after the invitations and before anything is published. What fixes the first half is
     * {@see AcceptInvitation}: it arrives holding a token and learns which identity the invitation concerns only
     * from the row it has already locked, so it has no freedom to yield. Both entry points here do have some —
     * {@see revokeForInvitedUser()} is even handed the person rather than the delivery record — and so does the
     * erasure; they conform because the accept cannot. The second half is the event store's: publishing takes the
     * projections' checkpoint row and holds it to the commit, so a revocation that published first would wait for
     * a person whose holder is waiting for that checkpoint.
     *
     * @throws UserNotFound when the invitations name an identity that no longer exists — a desync no write path
     *                      produces, surfaced rather than swallowed
     */
    private function pull(string $userId, Invitation ...$invitations): void
    {
        $user = $this->users->findByIdForUpdate($userId) ?? throw UserNotFound::withId($userId);

        foreach ($invitations as $invitation) {
            $invitation->revoke();
            $this->invitations->save($invitation);
            $this->eventBus->publish(...$invitation->pullDomainEvents());
        }

        if (!$user->isInvited() || !$this->provisionedTheIdentity(...$invitations)) {
            return;
        }

        $user->revokeInvitation();

        $this->users->save($user);
        $this->purgeMembership->purge($userId);
        $this->eventBus->publish(...$user->pullDomainEvents());
    }

    private function provisionedTheIdentity(Invitation ...$invitations): bool
    {
        return \array_any($invitations, static fn (Invitation $invitation): bool => $invitation->provisionsIdentity());
    }
}
