<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Domain\Repository;

/**
 * The identities whose latest sign-in lockout nobody has dealt with yet: no alert is owed about it and it was not
 * discharged. A read model for the maintenance tick; it answers candidacy, never who has to be told nor how soon after
 * the last alert, which {@see \Erpify\Iam\Identity\Domain\Entity\User::lockoutsOwedToAdministrators()} decides for each
 * candidate it re-reads.
 *
 * Anybody who locks is a candidate once, whatever they are, because whether a person is an administrator is a question
 * about an organization, and the failed sign-in that locked them names none.
 */
interface UnreportedLockoutDirectory
{
    /**
     * @return list<string> the ids of the identities, in id order
     */
    public function lockouts(): array;
}
