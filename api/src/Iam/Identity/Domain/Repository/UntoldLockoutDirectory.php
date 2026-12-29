<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Domain\Repository;

/**
 * The identities whose latest sign-in lockout their owner has not been told about. A read model for the maintenance
 * tick, so the overwhelmingly common one, which finds nobody, costs one statement and hydrates no aggregate.
 *
 * **It answers CANDIDACY, never the notification policy.** Whether the owner is owed a notice now — the suppression
 * window, the wait after a failure — is decided once, by {@see \Erpify\Iam\Identity\Domain\Entity\User::lockoutOwedToOwner()}. Restating any of
 * it here would put a second copy of the rule in SQL, where the two can disagree in the direction nothing observes: a
 * directory that filtered too hard would drop the identity before the aggregate ever saw it, and the aggregate's own
 * tests would stay green.
 *
 * Primitives in, primitives out: an id is all the sweep needs to re-read and act.
 */
interface UntoldLockoutDirectory
{
    /**
     * @return list<string> the ids of the identities, in id order
     */
    public function lockouts(): array;
}
