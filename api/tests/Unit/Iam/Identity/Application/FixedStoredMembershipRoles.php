<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Erpify\Organization\Membership\Application\StoredMembershipRoles;
use Erpify\Organization\Membership\Application\StoredMembershipRolesUnreadable;
use Override;

/**
 * A {@see StoredMembershipRoles} that answers with whatever the test seeded, or cannot be read at all.
 *
 * @internal
 */
final readonly class FixedStoredMembershipRoles implements StoredMembershipRoles
{
    /**
     * @param list<string> $valuesOutsideTheEnum
     *
     * @SuppressWarnings("PHPMD.BooleanArgumentFlag") a double told whether its store can be read
     */
    public function __construct(
        private array $valuesOutsideTheEnum = [],
        private int $malformed = 0,
        private bool $unreadable = false,
    ) {
    }

    #[Override]
    public function valuesOutsideTheEnum(): array
    {
        $this->refuseWhenUnreadable();

        return $this->valuesOutsideTheEnum;
    }

    #[Override]
    public function malformed(): int
    {
        $this->refuseWhenUnreadable();

        return $this->malformed;
    }

    private function refuseWhenUnreadable(): void
    {
        if ($this->unreadable) {
            throw StoredMembershipRolesUnreadable::because();
        }
    }
}
