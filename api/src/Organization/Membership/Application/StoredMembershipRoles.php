<?php

declare(strict_types=1);

namespace Erpify\Organization\Membership\Application;

use Erpify\Organization\Membership\Domain\MembershipStanding;

/**
 * Counts what is stored in `membership.roles` that no code can use, in every organization, for the control that
 * reports it. The runtime says nothing of either: {@see MembershipStanding} drops a value no `Role` case backs, because
 * authorization only grants, so only a read of the rows shows it.
 */
interface StoredMembershipRoles
{
    /**
     * The distinct values no live `Role` case backs, ordered so that two reads of the same rows say the same. The known
     * ones are taken from the enum, so retiring a case is enough for this to see what it leaves behind.
     *
     * @throws StoredMembershipRolesUnreadable when the read fails, so the caller reaches no verdict
     *
     * @return list<string>
     */
    public function valuesOutsideTheEnum(): array;

    /**
     * How many memberships hold something that is not a JSON array. It is a fault of its own because the runtime does
     * not absorb it: a scalar cannot be loaded into the entity, so its owner is answered with an error and not with
     * fewer permissions.
     *
     * @throws StoredMembershipRolesUnreadable when the read fails, so the caller reaches no verdict
     */
    public function malformed(): int;
}
