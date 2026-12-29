<?php

declare(strict_types=1);

namespace Erpify\Iam\Invitation\Domain\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Erpify\Iam\Invitation\Domain\Enum\InvitationStatus;
use Erpify\Iam\Invitation\Domain\Event\InvitationAccepted;
use Erpify\Iam\Invitation\Domain\Event\InvitationCreated;
use Erpify\Iam\Invitation\Domain\Event\InvitationEvent;
use Erpify\Iam\Invitation\Domain\Event\InvitationResent;
use Erpify\Iam\Invitation\Domain\Event\InvitationRevoked;
use Erpify\Iam\Invitation\Domain\Event\InvitationSent;
use Erpify\Iam\Invitation\Domain\Exception\InvalidInvitationTransition;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Kernel\Domain\Aggregate\AggregateRoot;
use Erpify\Shared\Privacy\Domain\PersonSubjectReference;
use Erpify\Shared\Token\Domain\SingleUseToken;
use Erpify\Shared\Uuid\Domain\Uuid;
use LogicException;
use SensitiveParameter;

/**
 * Invitation aggregate: an organization asks the holder of an address to join it with some roles. It carries the
 * organization, the address as somebody typed it, the roles, the at-rest {@see SingleUseToken} digest (never the raw
 * token) and its {@see InvitationStatus} lifecycle `CREATED → SENT → ACCEPTED|REVOKED|EXPIRED`.
 *
 * **It names no person until one accepts it.** An organization cannot be told whether the address already belongs to
 * somebody, so nothing is looked up when it is sent and nothing here depends on it. While it is pending `invitedUserId`
 * is an id of its own, which the register shows the row by; accepting replaces it with that of the person who joined,
 * which is another one even when nobody knew them: the same id would say that the address had no account.
 *
 * The address and the roles are there for as long as the invitation is pending and go with it, however it ends: they
 * are the personal data of somebody who may never have heard of the organization. `organizationId` is the organization
 * that invites, for as long as the invitation exists, and a foreign key holds it to one that exists.
 *
 * State-oriented persistence (ADR D5): the business needs the current snapshot of the invitation's lifecycle,
 * not its history as a ledger — auditability is event emission, not event sourcing. Single-use is
 * enforced by the consumer as the `ACCEPTED` status (the token value object itself never blocks a replay);
 * the accept use case retires the invitation in the same transaction as the person joins.
 *
 * Deliberately NOT an `AuditedEntity`: the `token_hash` is a security-sensitive credential digest that must
 * never enter the five-year audit trail — the invitation's observability is its domain events.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") one event per transition
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") one act per transition and one read per fact it carries
 */
#[ORM\Entity]
#[ORM\Table(name: 'iam_invitation')]
#[ORM\UniqueConstraint(
    name: 'uniq_iam_invitation_pending_address',
    columns: ['organization_id', 'address'],
    options: ['where' => "((status)::text = 'SENT'::text)"],
)]
#[ORM\Index(name: 'idx_iam_invitation_invited_user_id', columns: ['invited_user_id'])]
#[ORM\Index(name: 'idx_iam_invitation_organization_invited_user', columns: ['organization_id', 'invited_user_id'])]
final class Invitation extends AggregateRoot
{
    /**
     * How long an issued accept link stays redeemable, as an ISO-8601 duration. Issuing and re-issuing a link
     * are two use cases, and one window keeps them from drifting apart.
     */
    public const string TTL_SPEC = 'P3D';

    #[ORM\Column(name: 'organization_id', type: Types::GUID)]
    private readonly string $organizationId;

    #[ORM\Column(name: 'invited_user_id', type: Types::GUID)]
    #[PersonSubjectReference(erasedBy: 'src/Iam/Invitation/Application/PurgeUserInvitations.php')]
    private string $invitedUserId;

    /**
     * @param list<string>|null $roles
     */
    private function __construct(
        string $id,
        string $organizationId,
        string $invitedUserId,
        #[ORM\Column(length: 255, nullable: true)]
        #[SensitiveParameter]
        private ?string $address,
        #[ORM\Column(type: Types::JSON, nullable: true)]
        private ?array $roles,
        #[ORM\Column(name: 'token_hash', length: 64)]
        private string $tokenHash,
        #[ORM\Column(name: 'expires_at', type: Types::DATETIME_IMMUTABLE)]
        private DateTimeImmutable $expiresAt,
        #[ORM\Column(enumType: InvitationStatus::class)]
        private InvitationStatus $status,
    ) {
        parent::__construct();

        Uuid::ensure($organizationId);
        Uuid::ensure($invitedUserId);

        $this->id = $id;
        $this->organizationId = $organizationId;
        $this->invitedUserId = $invitedUserId;
    }

    /**
     * Mints a `CREATED` invitation from an already-minted {@see SingleUseToken} (its hash + absolute expiry). The raw
     * token never reaches the aggregate — only its digest is persisted.
     *
     * @param string $address in its canonical spelling, since one organization has one pending invitation to each
     */
    public static function create(
        string $id,
        string $organizationId,
        #[SensitiveParameter]
        string $address,
        SingleUseToken $token,
        Role ...$roles,
    ): self {
        $values = \array_values(\array_unique(\array_column($roles, 'value')));
        \sort($values);

        $invitation = new self(
            $id,
            $organizationId,
            Uuid::generate(),
            $address,
            $values,
            $token->toHash(),
            $token->expiresAt(),
            InvitationStatus::CREATED,
        );
        $invitation->recordOfOrganization(
            new InvitationCreated($invitation->invitedUserId, occurredOn: $invitation->getCreatedAt()),
        );

        return $invitation;
    }

    /**
     * The delivery transition `CREATED → SENT`.
     *
     * @throws InvalidInvitationTransition when the invitation is not `CREATED`
     */
    public function markSent(): void
    {
        $this->transitionTo(InvitationStatus::SENT, InvitationStatus::CREATED);
        $this->recordOfOrganization(new InvitationSent($this->invitedUserId, occurredOn: $this->updatedAt));
    }

    /**
     * Consumes the invitation `SENT → ACCEPTED` — the retire step of the accept flow, run in the same
     * transaction that makes the person a member so the single-use guarantee holds. From here on it names them.
     *
     * @throws InvalidInvitationTransition when the invitation is not `SENT`
     */
    public function accept(string $personId): void
    {
        Uuid::ensure($personId);

        $this->end(InvitationStatus::ACCEPTED);
        $this->invitedUserId = $personId;
        $this->recordOfOrganization(new InvitationAccepted($this->invitedUserId, occurredOn: $this->updatedAt));
    }

    /**
     * Administrator pull `SENT → REVOKED`, terminal.
     *
     * @throws InvalidInvitationTransition when the invitation is not `SENT`
     */
    public function revoke(): void
    {
        $this->end(InvitationStatus::REVOKED);
        $this->recordOfOrganization(new InvitationRevoked($this->invitedUserId, occurredOn: $this->updatedAt));
    }

    /**
     * Re-sends a still-live invitation with a fresh token, invalidating the previous digest. Stays `SENT`.
     *
     * @throws InvalidInvitationTransition when the invitation is not `SENT`
     */
    public function resend(SingleUseToken $newToken): void
    {
        if (InvitationStatus::SENT !== $this->status) {
            throw InvalidInvitationTransition::from($this->status, InvitationStatus::SENT);
        }

        $this->tokenHash = $newToken->toHash();
        $this->expiresAt = $newToken->expiresAt();
        $this->updatedAt = SystemClock::now();

        $this->recordOfOrganization(new InvitationResent($this->invitedUserId, occurredOn: $this->updatedAt));
    }

    /**
     * True only when the presented secret matches this invitation's digest in constant time AND the TTL has
     * not lapsed. Opaque by construction — a wrong secret and a lapsed token both fail as a plain false — so
     * the accept use case can collapse every dead-token case onto one response.
     */
    public function verify(#[SensitiveParameter] string $presentedSecret, DateTimeImmutable $now): bool
    {
        return SingleUseToken::fromHash($this->tokenHash, $this->expiresAt)->verify($presentedSecret, $now);
    }

    public function invitedUserId(): string
    {
        return $this->invitedUserId;
    }

    public function organizationId(): string
    {
        return $this->organizationId;
    }

    /**
     * @throws LogicException when the invitation is not pending, since it keeps no address then
     */
    public function address(): string
    {
        return $this->address ?? throw new LogicException('An invitation that ended keeps no address.');
    }

    /**
     * What the person is asked in for, in a stable order.
     *
     * @throws LogicException when the invitation is not pending, since it keeps no roles then
     *
     * @return list<Role>
     */
    public function roles(): array
    {
        return \array_map(
            Role::from(...),
            $this->roles ?? throw new LogicException('An invitation that ended keeps no roles.'),
        );
    }

    public function status(): InvitationStatus
    {
        return $this->status;
    }

    private function recordOfOrganization(InvitationEvent $event): void
    {
        $this->record($event->ofOrganization($this->organizationId));
    }

    private function end(InvitationStatus $status): void
    {
        $this->transitionTo($status, InvitationStatus::SENT);

        $this->address = null;
        $this->roles = null;
    }

    /**
     * @throws InvalidInvitationTransition when the current status is not the required predecessor
     */
    private function transitionTo(InvitationStatus $target, InvitationStatus $requiredFrom): void
    {
        if ($this->status !== $requiredFrom) {
            throw InvalidInvitationTransition::from($this->status, $target);
        }

        $this->status = $target;
        $this->updatedAt = SystemClock::now();
    }
}
