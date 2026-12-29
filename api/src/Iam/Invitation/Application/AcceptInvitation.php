<?php

declare(strict_types=1);

namespace Erpify\Iam\Invitation\Application;

use Closure;
use Erpify\Iam\Identity\Application\IdentityAddressLock;
use Erpify\Iam\Identity\Application\JoinOrganization;
use Erpify\Iam\Identity\Application\RecordRefusedAccountProof;
use Erpify\Iam\Identity\Application\SecondStep;
use Erpify\Iam\Identity\Domain\Email;
use Erpify\Iam\Identity\Domain\Exception\AccountDeactivated;
use Erpify\Iam\Identity\Domain\Exception\InvalidCurrentPassword;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Invitation\Domain\Entity\Invitation;
use Erpify\Iam\Invitation\Domain\Enum\InvitationStatus;
use Erpify\Iam\Invitation\Domain\Exception\InvalidToken;
use Erpify\Iam\Invitation\Domain\Exception\InvitationForExistingAccount;
use Erpify\Iam\Invitation\Domain\Repository\InvitationRepository;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Event\Domain\EventBus;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Tenancy\Application\OrganizationScope;
use Erpify\Shared\Uuid\Domain\Uuid;
use SensitiveParameter;

/**
 * Consumes a `<invitationId>.<secret>` token: the holder of the invited address becomes a member of the organization
 * that invites, with the roles it asked for, and the invitation is retired (`SENT → ACCEPTED`), in ONE transaction.
 *
 * **The link proves the mailbox, and that is enough only where there is no credential yet.** For an address nobody has,
 * or one whose identity never had a password, it sets the first one. For an account with a password it is not: the
 * person proves theirs, and their second factor when they hold one, and all that is written is the membership. A new
 * password sent to such an account is refused ({@see InvitationForExistingAccount}) and changes nothing. Somebody whose
 * account was deactivated meets the refusal of a dead link.
 *
 * The credentials are proven before the transaction, as everywhere an account re-proves them: what a refusal counts has
 * to stand, and no key is derived while the rows are held. So everything read before is read again under the locks, and
 * an account that appeared or went meanwhile is refused.
 *
 * Retiring the invitation in the same transaction is what makes the token single-use — the `ACCEPTED` status IS the
 * consumption. It is loaded under a pessimistic write lock, so two concurrent accepts of the same token serialise on
 * the row and the loser reads the retired status. Every dead-token case (malformed, non-existent, wrong secret,
 * expired, or already-consumed/revoked) raises the SAME opaque {@see InvalidToken} before any mutation, so they are
 * byte-identical and the reason is never revealed.
 *
 * **It acts for the organization that invites, whoever is signed in.** The browser that opens the link may hold a
 * session of another organization, and nothing this writes may be that one's: the invitation says which organization
 * it is of, and the whole transaction runs inside it.
 *
 * **The organization that invites is not told whether the address had an account.** Somebody new gets an id made now
 * and not the one the pending invitation was shown by, so that id is nobody's afterwards in either case. A refused
 * password is recorded about the account and not in this organization's trail ({@see RecordRefusedAccountProof}).
 *
 * The locks are the address, the invitation, then the person: the order an erasure takes them in too.
 *
 * Session establishment (programmatic login + anti-fixation regeneration) is the caller's job, run AFTER this
 * transaction commits — it lives in the HTTP adapter because it is a framework concern; this use case ends the
 * moment the domain state is durable.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") it is where the invitation, the person and the organization meet
 */
final readonly class AcceptInvitation
{
    public function __construct(
        private InvitationRepository $invitations,
        private JoinOrganization $joinOrganization,
        private IdentityAddressLock $addressLock,
        private EventBus $eventBus,
        private TransactionManager $transactionManager,
        private Clock $clock,
        private OrganizationScope $scope,
        private RecordRefusedAccountProof $refusedProofs,
    ) {
    }

    /**
     * What the proof's own work throws leaves here as it is: a wrong password, a refused code, a spent budget.
     *
     * @throws InvalidToken                 when the token is not eligible in any of the five cases
     * @throws InvitationForExistingAccount when a new password was sent and the address has an account with one
     * @throws InvalidCurrentPassword       when the credentials of an account were sent and the address has none, the
     *                                      answer a wrong password gets
     */
    public function accept(#[SensitiveParameter] string $presentedToken, AcceptanceProof $proof): AcceptedInvitation
    {
        [$invitationId, $secret] = $this->splitToken($presentedToken);

        $offered = $this->ensureLive($this->invitations->findByIdFresh($invitationId), $secret);
        $address = Email::from($offered->address());

        try {
            $proven = $this->prove($this->joinOrganization->accountOf($address), $invitationId, $proof);

            return $this->scope->within(
                $offered->organizationId(),
                fn (): AcceptedInvitation => $this->transactionManager->transactional(
                    function () use (
                        $offered,
                        $invitationId,
                        $secret,
                        $address,
                        $proven,
                    ): AcceptedInvitation {
                        $this->addressLock->hold($address);

                        $invitation = $this->ensureLive(
                            $this->invitations->findByIdForUpdate($offered->organizationId(), $invitationId),
                            $secret,
                        );

                        $personId = $this->admit($invitation, $invitationId, $address, $proven);

                        $invitation->accept($personId);
                        $this->invitations->save($invitation);
                        $this->eventBus->publish(...$invitation->pullDomainEvents());

                        return new AcceptedInvitation(
                            $address->toString(),
                            $invitation->organizationId(),
                            $proven instanceof SecondStep ? $proven : SecondStep::notRequired($personId),
                        );
                    },
                ),
            );
        } catch (AccountDeactivated) {
            throw new InvalidToken();
        }
    }

    /**
     * Whether the link opens a pending invitation, for a caller that will not go on to accept it.
     *
     * @throws InvalidToken when it does not
     */
    public function ensureOpens(#[SensitiveParameter] string $presentedToken): void
    {
        [$invitationId, $secret] = $this->splitToken($presentedToken);

        $this->ensureLive($this->invitations->findByIdFresh($invitationId), $secret);
    }

    /**
     * Which credentials are owed depends on the address and not on what was sent, so what was sent is checked against
     * it and never the other way round. A password that is not the account's is recorded before it is refused.
     *
     * @return (Closure(): HashedPassword)|SecondStep
     */
    private function prove(?string $accountId, string $invitationId, AcceptanceProof $proof): Closure|SecondStep
    {
        try {
            return $proof->proveFor($accountId);
        } catch (InvalidCurrentPassword $invalidCurrentPassword) {
            $this->refusedProofs->record($accountId, $invitationId);

            throw $invalidCurrentPassword;
        }
    }

    /**
     * @param (Closure(): HashedPassword)|SecondStep $proven
     */
    private function admit(
        Invitation $invitation,
        string $invitationId,
        #[SensitiveParameter]
        Email $address,
        Closure|SecondStep $proven,
    ): string {
        $roles = $invitation->roles();

        if ($proven instanceof SecondStep) {
            return $this->joinOrganization->asAccount($address, $proven->userId, $invitationId, ...$roles);
        }

        return $this->joinOrganization->asNewcomer($address, $proven, $invitationId, ...$roles)
            ?? throw new InvitationForExistingAccount();
    }

    /**
     * @throws InvalidToken when the link does not open a pending invitation
     */
    private function ensureLive(?Invitation $invitation, #[SensitiveParameter] string $secret): Invitation
    {
        if (
            !$invitation instanceof Invitation
            || !$invitation->verify($secret, $this->clock->now())
            || InvitationStatus::SENT !== $invitation->status()
        ) {
            throw new InvalidToken();
        }

        return $invitation;
    }

    /**
     * Splits the `<invitationId>.<secret>` selector-verifier. Any malformed shape — no separator, empty half,
     * or a non-UUID selector — is the same opaque {@see InvalidToken}, so a tampered token never leaks a
     * distinct error. The selector is validated as a UUID here rather than letting the repository lookup throw
     * a different `invalid-uuid` type that would break the five-case opacity.
     *
     * @return array{0: string, 1: string}
     */
    private function splitToken(#[SensitiveParameter] string $presentedToken): array
    {
        $separator = \strpos($presentedToken, '.');

        if (false === $separator || 0 === $separator) {
            throw new InvalidToken();
        }

        $invitationId = \substr($presentedToken, 0, $separator);
        $secret = \substr($presentedToken, $separator + 1);

        if ('' === $secret || !Uuid::isValid($invitationId)) {
            throw new InvalidToken();
        }

        return [$invitationId, $secret];
    }
}
