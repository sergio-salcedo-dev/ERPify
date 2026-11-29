<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\Entity\User;

/**
 * Which notices one identity's second factor owes, as {@see NotifySecondStepNotices} read them under the rows'
 * locks: the lock not yet told, and the cleared refusals not yet told.
 */
final readonly class OwedSecondStepNotice
{
    public function __construct(
        public User $owner,
        public bool $lockNotice,
        public bool $clearedFailuresNotice,
    ) {
    }
}
