<?php

declare(strict_types=1);

namespace Erpify\Iam\Invitation\Application;

use DateInterval;
use Erpify\Iam\Invitation\Domain\Entity\Invitation;
use Erpify\Iam\Invitation\Domain\Exception\InvitationNotFound;
use Erpify\Iam\Invitation\Domain\Exception\ResendableInvitationNotFound;
use Erpify\Iam\Invitation\Domain\Repository\InvitationRepository;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Event\Domain\EventBus;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Tenancy\Application\TenantContext;
use Erpify\Shared\Token\Domain\SingleUseToken;
use Erpify\Shared\Uuid\Domain\Uuid;
use LogicException;
use SensitiveParameter;

/**
 * Re-sends a still-live invitation with a fresh token: the previous token is invalidated (its digest is
 * replaced), a new one is delivered by email, and {@see \Erpify\Iam\Invitation\Domain\Event\InvitationResent}
 * is published. The invitation stays `SENT`. Reusing the previous link after a resend collapses to the opaque
 * wall.
 *
 * It goes to the address the invitation carries, whoever holds it by now, and no account is read.
 *
 * Both entry points reach the invitations of the organization in context and no other. There are two for the reason
 * {@see RevokeInvitation} has two: the CLI holds the invitation id it was handed, while the console holds a row of the
 * users register.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") one transaction over the row, its new token and its trail
 */
final readonly class ResendInvitation
{
    public function __construct(
        private InvitationRepository $invitations,
        private SendInvitationEmailBestEffort $emailSender,
        private EventBus $eventBus,
        private TransactionManager $transactionManager,
        private Clock $clock,
        private RecordInvitationAudit $audit,
        private TenantContext $tenant,
    ) {
    }

    /**
     * @throws InvitationNotFound when the id resolves to no invitation of the organization in context
     */
    public function resend(string $invitationId): IssuedInvitation
    {
        Uuid::ensure($invitationId);

        return $this->mail($this->transactionManager->transactional(
            fn (): array => $this->reissue(
                $this->invitations->findByIdForUpdate($this->tenant->organizationId(), $invitationId)
                    ?? throw new InvitationNotFound($invitationId),
            ),
        ));
    }

    /**
     * @throws ResendableInvitationNotFound when no pending invitation is shown by that id
     */
    public function resendForInvitedUser(string $userId): IssuedInvitation
    {
        Uuid::ensure($userId);

        return $this->mail($this->transactionManager->transactional(
            fn (): array => $this->reissue(
                $this->invitations->findSentByInvitedUserForUpdate($this->tenant->organizationId(), $userId)
                    ?? throw new ResendableInvitationNotFound($userId),
            ),
        ));
    }

    /**
     * Swaps the invitation's digest for a fresh one and returns the raw `<selector>.<secret>` accept token — the
     * only copy of the secret, which leaves this class solely towards the email and the caller.
     *
     * @return array{string, string} the address and the token
     */
    private function reissue(Invitation $invitation): array
    {
        $generated = SingleUseToken::mint($this->clock->now()->add(new DateInterval(Invitation::TTL_SPEC)));

        $invitation->resend($generated->token);

        $this->invitations->save($invitation);
        $this->audit->resent($invitation);
        $this->eventBus->publish(...$invitation->pullDomainEvents());

        $selector = $invitation->getId() ?? throw new LogicException('A persisted invitation carries an id.');

        return [$invitation->address(), $selector . '.' . $generated->plaintext()];
    }

    /**
     * After the commit, so a link that is mailed is one that works.
     *
     * @param array{string, string} $issued
     */
    private function mail(#[SensitiveParameter] array $issued): IssuedInvitation
    {
        [$address, $acceptToken] = $issued;

        return new IssuedInvitation($acceptToken, $this->emailSender->send($address, $acceptToken));
    }
}
