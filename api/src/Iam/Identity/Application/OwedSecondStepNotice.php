<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\Entity\User;

/**
 * Which notices one identity's second factor owes, as {@see NotifySecondStepNotices} read them under the rows'
 * locks: the lock not yet told, as its ordinal, and the cleared refusals and recovery-code uses not yet
 * told, as their numbers. Each is what the stamp discharges afterwards, so a lock tripped again, refusals cleared again
 * or a code used again while the mail was in flight stay owed rather than being stamped by a notice that never
 * reported them. The factor's id travels with them, so a factor deleted and enrolled again while the mail was in
 * flight — a new row under the same identity — is never stamped by a notice about the one it replaced.
 *
 * The lock owed is the one in force when it is untold, or one a recovery code lifted before the tick; `lockLifted`
 * says which, because the notice of a lock already lifted cannot tell its owner to have it unlocked.
 */
final readonly class OwedSecondStepNotice
{
    /**
     * @SuppressWarnings("PHPMD.BooleanArgumentFlag") a fact read with the others, not a switch of behaviour
     */
    public function __construct(
        public User $owner,
        public string $factorId,
        public ?int $noticedLock,
        public int $clearedFailures,
        public int $recoveryCodesUsed,
        public bool $lockLifted,
    ) {
    }

    /** Whether the lock owed was lifted before its notice. */
    public function owedLockWasLifted(): bool
    {
        return $this->owesLockNotice() && $this->lockLifted;
    }

    public function owesLockNotice(): bool
    {
        return null !== $this->noticedLock;
    }

    public function owesClearedFailuresNotice(): bool
    {
        return 0 < $this->clearedFailures;
    }

    public function owesRecoveryCodeNotice(): bool
    {
        return 0 < $this->recoveryCodesUsed;
    }

    /** Whether this owes something `$told` did not tell. */
    public function owesMoreThan(self $told): bool
    {
        return $this->owesLockNotice() && !$told->owesLockNotice()
            || $this->clearedFailures > $told->clearedFailures
            || $this->recoveryCodesUsed > $told->recoveryCodesUsed;
    }

    public function owesAnyNotice(): bool
    {
        return $this->owesLockNotice() || $this->owesClearedFailuresNotice() || $this->owesRecoveryCodeNotice();
    }
}
