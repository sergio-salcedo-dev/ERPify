<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\Enum\IdentityStatus;

/**
 * The accounts no organization has as a member. No administrator reaches one and it cannot sign in, so nothing in the
 * application shows it: only the operator can give it to an organization or erase it.
 *
 * An `INVITED` or `REVOKED` one is among them. It never had a credential, so it is given to nobody: it is erased, or
 * put in service by whoever accepts an invitation to its address.
 *
 * One whose address has a pending invitation is not among them: the person has still to answer, and there is nothing to
 * decide. It is among them again once the invitation ends without that.
 */
interface AccountsOfNoOrganization
{
    /**
     * @return array<string, IdentityStatus> by the id of the account, in the order of the ids
     */
    public function all(): array;
}
