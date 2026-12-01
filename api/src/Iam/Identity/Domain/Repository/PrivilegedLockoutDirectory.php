<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Domain\Repository;

/**
 * The identities whose sign-in lockout, tripped while they held `ADMIN`, the other active administrators have not been
 * alerted about since. A read model for the maintenance tick that alerts them; it answers candidacy, never the
 * once-a-day window, which {@see \Erpify\Iam\Identity\Domain\Entity\User::lockoutOwedToAdministrators()} decides
 * for each candidate it re-reads.
 *
 * Bounded by the administrators: only an identity holding `ADMIN` when its lock tripped is ever a candidate, and an
 * alert that reported its lockout ends its candidacy until it is locked again.
 */
interface PrivilegedLockoutDirectory
{
    /**
     * @return list<string> the ids of the identities owed the alert, in id order
     */
    public function owedAlerts(): array;
}
