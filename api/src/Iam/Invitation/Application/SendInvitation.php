<?php

declare(strict_types=1);

namespace Erpify\Iam\Invitation\Application;

use DateInterval;
use Erpify\Iam\Identity\Application\AdministrationLock;
use Erpify\Iam\Identity\Application\InviteUser;
use Erpify\Iam\Identity\Domain\Exception\AdministrationNoLongerHeld;
use Erpify\Iam\Invitation\Domain\Entity\Invitation;
use Erpify\Iam\Invitation\Domain\Exception\InvitedIdentityUnavailable;
use Erpify\Iam\Invitation\Domain\Repository\InvitationRepository;
use Erpify\Organization\Membership\Application\GrantMembership;
use Erpify\Organization\Membership\Application\OrganizationMembers;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Event\Domain\EventBus;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Tenancy\Application\TenantContext;
use Erpify\Shared\Token\Domain\SingleUseToken;
use Erpify\Shared\Uuid\Domain\Uuid;
use SensitiveParameter;

/**
 * Orchestrates a new invitation across three contexts, in ONE transaction: it provisions the `INVITED` identity
 * ({@see InviteUser}), funnels it through {@see GrantMembership} so nobody is onboarded without exactly one
 * membership, in the organization in context, then mints the {@see Invitation} (`CREATED → SENT`) carrying the token
 * digest — and publishes its events on the outbox. The email is sent AFTER commit (its plaintext token never touches
 * the transaction or a domain event).
 *
 * **An address another organization knows is answered as one nobody has**: same status, same body, same mail. What is
 * written differs: this organization's own invitation, marked as one that provisioned nobody, and nothing else. The
 * person, their roles and their membership are the other organization's, so the roles asked for here are neither kept
 * nor audited, the person is not in this organization's list, and the link is refused. An address this organization
 * invited or counts as a member is refused as a duplicate, which tells it nothing it did not know.
 *
 * **An invitation that hands out `ADMIN` is an act on who administers the organization**, so it waits for the others
 * and is refused to somebody who stopped being an administrator meanwhile ({@see AdministrationLock}). Nothing is
 * written then, whoever the address belongs to.
 *
 * The single reusable use case behind both the CLI now and the management HTTP surface later (OCP): the command
 * is a thin adapter over the returned {@see IssuedInvitation}; a future endpoint wraps the very same call. The
 * raw `<invitationId>.<secret>` composite is returned once so a caller can hand it over out of band when the
 * email did not get out — never logged, never persisted.
 *
 * The object coupling is essential complexity: an atomic onboarding necessarily coordinates three contexts
 * (identity provisioning, membership grant, invitation) plus the token, mailer, event bus and transaction —
 * each a published seam or core building block. Splitting it would fracture the single transaction that is its
 * whole point, so the coupling is accepted rather than diffused through indirection.
 *
 * The post-commit email is best-effort: the invitation is already durable, so a mailer fault must not abort the
 * caller mid-hand-over. The fault is *available* to the caller on {@see IssuedInvitation} rather than only
 * logged, because an invitation that is live and undeliverable is precisely the state whose only remedy —
 * handing the token over out of band — needs whoever is holding the prompt to know it happened. The console
 * adapters act on it; {@see \Erpify\Iam\Invitation\Infrastructure\Http\CreateInvitationController} still
 * answers `201` and drops it, since surfacing it there would change the wire contract.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
final readonly class SendInvitation
{
    public function __construct(
        private InviteUser $inviteUser,
        private GrantMembership $grantMembership,
        private InvitationRepository $invitations,
        private SendInvitationEmailBestEffort $emailSender,
        private EventBus $eventBus,
        private TransactionManager $transactionManager,
        private Clock $clock,
        private TenantContext $tenant,
        private OrganizationMembers $members,
        private AdministrationLock $administrationLock,
    ) {
    }

    /**
     * @throws AdministrationNoLongerHeld when it hands out ADMIN and the acting person no longer administers the
     *                                    organization (403)
     */
    public function invite(#[SensitiveParameter] string $email, Role ...$roles): IssuedInvitation
    {
        $written = $this->transactionManager->transactional(
            fn (): WrittenInvitation => $this->write($email, ...$roles),
        );

        return new IssuedInvitation($written->acceptToken, $this->mail($written));
    }

    /**
     * Everything but the mail, for a caller whose own transaction creates more than the invitation. MUST run inside
     * one; {@see mail()} follows its commit.
     */
    public function write(#[SensitiveParameter] string $email, Role ...$roles): WrittenInvitation
    {
        $invitationId = Uuid::generate();
        $generated = SingleUseToken::mint($this->clock->now()->add(new DateInterval(Invitation::TTL_SPEC)));

        if (\in_array(Role::ADMIN, $roles, true)) {
            $this->administrationLock->take();
        }

        [$invitation, $address] = $this->issue($invitationId, $email, $generated->token, ...$roles);
        $invitation->markSent();

        $this->invitations->save($invitation);
        $this->eventBus->publish(...$invitation->pullDomainEvents());

        return new WrittenInvitation($invitationId, $address, $invitationId . '.' . $generated->plaintext());
    }

    /**
     * @return bool whether the mailer took it
     */
    public function mail(WrittenInvitation $written): bool
    {
        return $this->emailSender->send($written->address, $written->acceptToken);
    }

    /**
     * Somebody this organization invited or counts as a member is left for {@see InviteUser::invite()} to refuse as a
     * duplicate.
     *
     * @return array{Invitation, string} the invitation and the address its mail goes to
     */
    private function issue(
        string $invitationId,
        #[SensitiveParameter]
        string $email,
        SingleUseToken $token,
        Role ...$roles,
    ): array {
        $organizationId = $this->tenant->organizationId();
        $known = $this->inviteUser->whoeverHas($email);

        $knownId = $known?->getId();
        $address = $known?->email();

        if (null !== $knownId && !$this->wasAlreadyInvitedOrJoined($organizationId, $knownId)) {
            return [Invitation::toKnownIdentity($invitationId, $organizationId, $knownId, $token), $address];
        }

        $user = $this->inviteUser->invite($email, ...$roles);
        $userId = $user->getId() ?? throw InvitedIdentityUnavailable::withoutId();
        $this->grantMembership->grantIn($organizationId, $userId, ...$roles);

        return [Invitation::create($invitationId, $organizationId, $userId, $token), $user->email()];
    }

    /** The invitations outlive a revocation, so an address refused once as a duplicate goes on being one. */
    private function wasAlreadyInvitedOrJoined(string $organizationId, string $userId): bool
    {
        return $this->invitations->hasInvited($organizationId, $userId)
            || $this->members->include($userId);
    }
}
