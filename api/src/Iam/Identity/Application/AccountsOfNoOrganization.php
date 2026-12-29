<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\Enum\IdentityStatus;

/**
 * The accounts no organization has as a member. No administrator reaches one and it cannot sign in, so nothing in the
 * application shows it: only the operator can give it to an organization or erase it.
 *
 * A withdrawn invitee is not one. It keeps no membership by design, and the organization that created it still
 * reaches it.
 */
interface AccountsOfNoOrganization
{
    /**
     * @return array<string, IdentityStatus> by the id of the account, in the order of the ids
     */
    public function all(): array;
}
