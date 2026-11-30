<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use DateTimeImmutable;
use Erpify\Iam\Identity\Domain\Entity\User;

/**
 * Which notices one identity's second factor owes, as {@see NotifySecondStepNotices} read them under the rows'
 * locks: the lock not yet told, as the instant it tripped, and the cleared refusals not yet told, as their number.
 * Both are what the stamp discharges afterwards, so a lock tripped again or refusals cleared again while the mail was
 * in flight stay owed rather than being stamped by a notice that never reported them.
 */
final readonly class OwedSecondStepNotice
{
    public function __construct(
        public User $owner,
        public ?DateTimeImmutable $noticedLock,
        public int $clearedFailures,
    ) {
    }

    public function owesLockNotice(): bool
    {
        return $this->noticedLock instanceof DateTimeImmutable;
    }

    public function owesClearedFailuresNotice(): bool
    {
        return 0 < $this->clearedFailures;
    }
}
