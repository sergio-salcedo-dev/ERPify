<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\Entity\TotpFactor;

/**
 * What a factor's row still owed its owner at the moment it was deleted: the recovery codes used and the wrong codes
 * cleared since their last notices, and whether a lock was in force that nobody had been told about. Read under the
 * factor's row lock just before the deletion, so the notice that announces the deletion can carry what the tick would
 * otherwise have sent and now never will — the use of the very recovery code that proved the deletion included.
 */
final readonly class UntoldSecondStepFacts
{
    public function __construct(
        public int $recoveryCodesUsed,
        public int $clearedFailures,
        public bool $lockUntold,
    ) {
    }

    public static function owedBy(TotpFactor $factor): self
    {
        return new self(
            $factor->recoveryCodesUsedPendingNotice(),
            $factor->clearedFailuresPendingNotice(),
            $factor->awaitsLockNotice(),
        );
    }
}
