<?php

declare(strict_types=1);

namespace Erpify\Organization\Membership\Domain;

use Erpify\Organization\Membership\Domain\Enum\MembershipStatus;
use Erpify\Shared\Access\Domain\Role;

/**
 * What a person is in one organization: whether they may work there, and with which roles.
 *
 * A stored value no {@see Role} backs is dropped. Authorization only ever grants, so an unknown one can concede
 * nothing, and refusing the whole row for it would lock the person out of what they do hold.
 */
final readonly class MembershipStanding
{
    /**
     * @param list<Role> $roles
     */
    public function __construct(
        public MembershipStatus $status,
        public array $roles,
    ) {
    }

    /**
     * @param array<mixed> $storedRoles
     */
    public static function fromStored(MembershipStatus $status, array $storedRoles): self
    {
        return new self($status, \array_values(\array_filter(
            \array_map(Role::tryFrom(...), \array_filter($storedRoles, \is_string(...))),
        )));
    }

    public function isActive(): bool
    {
        return MembershipStatus::ACTIVE === $this->status;
    }

    /**
     * Whether the person holds `ADMIN` here, suspended or not. Ask {@see administers()} for whether they can use it.
     */
    public function holdsAdministration(): bool
    {
        return \in_array(Role::ADMIN, $this->roles, true);
    }

    public function administers(): bool
    {
        return $this->isActive() && $this->holdsAdministration();
    }
}
