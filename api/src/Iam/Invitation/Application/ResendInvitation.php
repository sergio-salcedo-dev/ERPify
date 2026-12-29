<?php

declare(strict_types=1);

namespace Erpify\Iam\Invitation\Application;

use DateInterval;
use Erpify\Iam\Identity\Application\RecordInvitationAudit;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Iam\Invitation\Domain\Entity\Invitation;
use Erpify\Iam\Invitation\Domain\Exception\InvitationNotFound;
use Erpify\Iam\Invitation\Domain\Exception\InvitedIdentityUnavailable;
use Erpify\Iam\Invitation\Domain\Exception\ResendableInvitationNotFound;
use Erpify\Iam\Invitation\Domain\Repository\InvitationRepository;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Event\Domain\EventBus;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Tenancy\Application\TenantContext;
use Erpify\Shared\Token\Domain\SingleUseToken;
use Erpify\Shared\Uuid\Domain\Uuid;
use LogicException;

/**
 * Re-sends a still-live invitation with a fresh token: the previous token is invalidated (its digest is
 * replaced), a new one is delivered by email, and {@see \Erpify\Iam\Invitation\Domain\Event\InvitationResent}
 * is published. The invitation stays `SENT`. Reusing the previous link after a resend collapses to the opaque
 * wall.
 *
 * Both entry points reach the invitations of the organization in context and no other.
 *
 * Two entry points for the same act, for the reason {@see RevokeInvitation} has two: the CLI holds the
 * invitation id it was handed, while the console holds a row of the users register, which knows the person and
 * not the delivery record — so {@see resendForInvitedUser()} resolves the invitations here, inside the context
 * that owns `invited_user_id`.
 *
 * Each resend records who resent the person's invitation through {@see RecordInvitationAudit}, the seam the
 * identity context publishes for it, inside this transaction and after the invitations are locked — the order
 * the erasure takes them in. The identity is locked before anything is published: publishing takes the
 * projections' checkpoint row and holds it to the commit, so a resend that published first would wait for a person
 * whose holder is waiting for that checkpoint.
 *
 * The object coupling is the two entry points sharing one reissue: each adds the not-found answer its own
 * caller is owed, over the same token, mailer, event bus, audit and transaction collaborators.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class ResendInvitation
{
    public function __construct(
        private InvitationRepository $invitations,
        private UserRepository $users,
        private SendInvitationEmailBestEffort $emailSender,
        private EventBus $eventBus,
        private TransactionManager $transactionManager,
        private Clock $clock,
        private RecordInvitationAudit $audit,
        private TenantContext $tenant,
    ) {
    }

    /**
     * @throws InvitationNotFound         when the id resolves to no invitation
     * @throws InvitedIdentityUnavailable when the invitation names an identity that is gone or withdrawn
     */
    public function resend(string $invitationId): IssuedInvitation
    {
        Uuid::ensure($invitationId);

        [$recipientEmail, $acceptToken] = $this->transactionManager->transactional(
            function () use ($invitationId): array {
                $invitation = $this->invitations->findByIdForUpdate($this->tenant->organizationId(), $invitationId)
                    ?? throw new InvitationNotFound($invitationId);

                $user = $this->users->findByIdForUpdate($invitation->invitedUserId())
                    ?? throw InvitedIdentityUnavailable::missing();

                // The invitation's own `SENT` guard is not sufficient: revoking one of several invitations
                // addressed to the same user withdraws the identity once and leaves the others live, so a
                // `SENT` row can point at an identity that can never activate. Re-tokenising it would mail a
                // fresh link whose only possible outcome is the opaque wall.
                if (!$this->canBeResent($invitation, $user->isInvited())) {
                    throw InvitedIdentityUnavailable::withdrawn();
                }

                $acceptToken = $this->reissue($invitation, $invitationId);
                $this->audit->resent($invitation->invitedUserId());

                return [$user->email(), $acceptToken];
            },
        );

        return new IssuedInvitation($acceptToken, $this->emailSender->send($recipientEmail, $acceptToken));
    }

    /**
     * Re-sends EVERY still-live invitation addressed to a user, in one transaction, then mails each fresh link
     * after the commit. More than one is defensive rather than expected — no write path produces it, but
     * `invited_user_id` carries no uniqueness — and re-tokenising them all is the answer that leaves no row
     * behind holding a link the operator believes was replaced. Each returned outcome carries its own
     * `mailerAccepted`, so the caller can tell a delivered set from one the mailer refused.
     *
     * The read takes the row locks, so an invitee accepting concurrently drops out of the set rather than
     * raising an invalid transition; an accept that lands first leaves nothing to resend, which is the 404
     * below. An identity that is no longer `INVITED` is the same answer: from the console's side there is no
     * pending invitation to re-deliver, and mailing one would only ever meet the opaque wall.
     *
     * @throws ResendableInvitationNotFound when the user has no `SENT` invitation, or is no longer pending
     * @throws InvitedIdentityUnavailable   when the invitations name an identity that no longer exists — a
     *                                      desync no write path produces, surfaced rather than swallowed
     *
     * @return list<IssuedInvitation> one per re-sent invitation, never empty
     */
    public function resendForInvitedUser(string $userId): array
    {
        Uuid::ensure($userId);

        [$recipientEmail, $acceptTokens] = $this->transactionManager->transactional(
            function () use ($userId): array {
                $invitations = $this->invitations->findSentByInvitedUserForUpdate(
                    $this->tenant->organizationId(),
                    $userId,
                );

                if ([] === $invitations) {
                    throw new ResendableInvitationNotFound($userId);
                }

                $user = $this->users->findByIdForUpdate($userId) ?? throw InvitedIdentityUnavailable::missing();

                $resendable = \array_filter(
                    $invitations,
                    fn (Invitation $invitation): bool => $this->canBeResent($invitation, $user->isInvited()),
                );

                if ([] === $resendable) {
                    throw new ResendableInvitationNotFound($userId);
                }

                $acceptTokens = [];

                foreach ($resendable as $invitation) {
                    $acceptTokens[] = $this->reissue($invitation, $this->idOf($invitation));
                }

                // One row per act, not per invitation: several live rows for one person are one decision.
                $this->audit->resent($userId);

                return [$user->email(), $acceptTokens];
            },
        );

        return \array_map(
            fn (string $acceptToken): IssuedInvitation => new IssuedInvitation(
                $acceptToken,
                $this->emailSender->send($recipientEmail, $acceptToken),
            ),
            $acceptTokens,
        );
    }

    /**
     * Swaps the invitation's digest for a fresh one and returns the raw `<selector>.<secret>` accept token — the
     * only copy of the secret, which leaves this class solely towards the email and the caller.
     */
    private function reissue(Invitation $invitation, string $selector): string
    {
        $generated = SingleUseToken::mint($this->clock->now()->add(new DateInterval(Invitation::TTL_SPEC)));

        $invitation->resend($generated->token);

        $this->invitations->save($invitation);
        $this->eventBus->publish(...$invitation->pullDomainEvents());

        return $selector . '.' . $generated->plaintext();
    }

    /**
     * An identity this organization created is pending until it is accepted or withdrawn. Somebody who was already here
     * when they were invited is whatever another organization made of them, and that is not this one's to learn: their
     * invitation is resent whatever they are.
     */
    private function canBeResent(Invitation $invitation, bool $isInvited): bool
    {
        return !$invitation->provisionsIdentity() || $isInvited;
    }

    private function idOf(Invitation $invitation): string
    {
        return $invitation->getId() ?? throw new LogicException('A persisted invitation carries an id.');
    }
}
