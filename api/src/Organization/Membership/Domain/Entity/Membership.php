<?php

declare(strict_types=1);

namespace Erpify\Organization\Membership\Domain\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Erpify\Organization\Membership\Domain\Enum\MembershipStatus;
use Erpify\Organization\Membership\Domain\Event\MembershipReinstated;
use Erpify\Organization\Membership\Domain\Event\MembershipRolesChanged;
use Erpify\Organization\Membership\Domain\Event\MembershipSuspended;
use Erpify\Organization\Membership\Domain\Exception\InvalidMembershipTransition;
use Erpify\Organization\Membership\Domain\MembershipStanding;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Event\Domain\OrganizationDomainEvent;
use Erpify\Shared\Kernel\Domain\Aggregate\AggregateRoot;
use Erpify\Shared\Privacy\Domain\PersonSubjectReference;
use Erpify\Shared\Uuid\Domain\Uuid;

/**
 * What a person is in one organization: that they belong to it, whether they may work there, and with which roles.
 *
 * It is the only authority on both. The identity holds neither, because a person has them in an organization and not by
 * themselves: a role or a suspension here says nothing about any other place the same account signs in to. What the
 * account itself may do, whether it is deactivated or locked, is the identity's.
 *
 * A person has one membership for each organization they belong to, and never two of one (the UNIQUE of the pair). It
 * is granted before the person is ever active and removed when the invitation that granted it is revoked unaccepted.
 *
 * Cross-module references are by id, never a mapped association: `userId` points at an `Iam\Identity\User`
 * and `organizationId` at an {@see \Erpify\Organization\Organization\Domain\Entity\Organization}; the foreign key to
 * the organization is re-injected schema-aware by a `postGenerateSchema` listener, so no object graph crosses a
 * module boundary.
 */
#[ORM\Entity]
#[ORM\Table(name: 'membership')]
#[ORM\UniqueConstraint(name: Membership::ONE_PER_ORGANIZATION, columns: ['user_id', 'organization_id'])]
#[ORM\Index(name: 'idx_membership_organization_id', columns: ['organization_id'])]
final class Membership extends AggregateRoot
{
    public const string ONE_PER_ORGANIZATION = 'uniq_membership_user_id_organization_id';

    #[ORM\Column(name: 'user_id', type: Types::GUID)]
    #[PersonSubjectReference(erasedBy: 'src/Organization/Membership/Application/PurgeUserMembership.php')]
    private string $userId;

    #[ORM\Column(name: 'organization_id', type: Types::GUID)]
    private readonly string $organizationId;

    /**
     * @var list<string> the backing values, never the enum objects: what is stored is what a migration can read
     */
    #[ORM\Column(type: Types::JSON, options: ['default' => '[]'])]
    private array $roles;

    private function __construct(
        string $id,
        string $userId,
        string $organizationId,
        #[ORM\Column(enumType: MembershipStatus::class, options: ['default' => MembershipStatus::ACTIVE->value])]
        private MembershipStatus $status,
        Role ...$roles,
    ) {
        parent::__construct();

        Uuid::ensure($userId);
        Uuid::ensure($organizationId);

        $this->id = $id;
        $this->userId = $userId;
        $this->organizationId = $organizationId;
        $this->roles = $this->distinctValues($roles);
    }

    public static function grant(string $id, string $userId, string $organizationId, Role ...$roles): self
    {
        return new self($id, $userId, $organizationId, MembershipStatus::ACTIVE, ...$roles);
    }

    /**
     * Replaces the whole set. It is allowed while suspended: the roles are what the person will have when the
     * suspension is lifted.
     */
    public function changeRoles(Role ...$roles): void
    {
        $this->roles = $this->distinctValues($roles);
        $this->updatedAt = SystemClock::now();
        $this->recordHere(
            new MembershipRolesChanged($this->id(), $this->userId, $this->standing()->roles, null, $this->updatedAt),
        );
    }

    /**
     * @throws InvalidMembershipTransition when it is suspended already
     */
    public function suspend(): void
    {
        $this->become(MembershipStatus::SUSPENDED);
        $this->recordHere(new MembershipSuspended($this->id(), $this->userId, null, $this->updatedAt));
    }

    /**
     * @throws InvalidMembershipTransition when it is not suspended
     */
    public function reinstate(): void
    {
        $this->become(MembershipStatus::ACTIVE);
        $this->recordHere(new MembershipReinstated($this->id(), $this->userId, null, $this->updatedAt));
    }

    public function standing(): MembershipStanding
    {
        return MembershipStanding::fromStored($this->status, $this->roles);
    }

    public function userId(): string
    {
        return $this->userId;
    }

    public function organizationId(): string
    {
        return $this->organizationId;
    }

    private function become(MembershipStatus $status): void
    {
        if ($this->status === $status) {
            throw InvalidMembershipTransition::from($this->status, $status);
        }

        $this->status = $status;
        $this->updatedAt = SystemClock::now();
    }

    private function recordHere(OrganizationDomainEvent $event): void
    {
        $this->record($event->ofOrganization($this->organizationId));
    }

    /**
     * @param array<Role> $roles
     *
     * @return list<string>
     */
    private function distinctValues(array $roles): array
    {
        return \array_values(\array_unique(\array_map(static fn (Role $role): string => $role->value, $roles)));
    }
}
