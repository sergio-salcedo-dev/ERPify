<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use DateTimeImmutable;
use Erpify\Iam\Identity\Domain\Entity\User;

/**
 * Which notices one identity's second factor owes, as {@see NotifySecondStepNotices} read them under the rows'
 * locks: the lock not yet told, as the instant it tripped, and the cleared refusals and recovery-code uses not yet
 * told, as their numbers. Each is what the stamp discharges afterwards, so a lock tripped again, refusals cleared again
 * or a code used again while the mail was in flight stay owed rather than being stamped by a notice that never
 * reported them. The factor's id travels with them, so a factor deleted and enrolled again while the mail was in
 * flight — a new row under the same identity — is never stamped by a notice about the one it replaced.
 *
 * The lock owed is the one in force when it is untold, or one a recovery code lifted before the tick; `lockInForce`
 * says which, because the notice of a lock already lifted cannot tell its owner to have it unlocked.
 */
final readonly class OwedSecondStepNotice
{
    public function __construct(
        public User $owner,
        public string $factorId,
        public ?DateTimeImmutable $noticedLock,
        public int $clearedFailures,
        public int $recoveryCodesUsed,
        public ?DateTimeImmutable $lockInForce = null,
    ) {
    }

    /**
     * Whether the lock owed was lifted before its notice: no lock is in force any more, or a later one is.
     */
    public function owedLockWasLifted(): bool
    {
        return $this->noticedLock instanceof DateTimeImmutable
            && $this->lockInForce?->format('U.u') !== $this->noticedLock->format('U.u');
    }

    public function owesLockNotice(): bool
    {
        return $this->noticedLock instanceof DateTimeImmutable;
    }

    public function owesClearedFailuresNotice(): bool
    {
        return 0 < $this->clearedFailures;
    }

    public function owesRecoveryCodeNotice(): bool
    {
        return 0 < $this->recoveryCodesUsed;
    }

    public function owesAnyNotice(): bool
    {
        return $this->owesLockNotice() || $this->owesClearedFailuresNotice() || $this->owesRecoveryCodeNotice();
    }
}
