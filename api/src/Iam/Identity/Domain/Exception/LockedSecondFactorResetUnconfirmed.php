<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Domain\Exception;

use Erpify\Shared\ErrorContract\Domain\Exception\Conflict;
use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;

/**
 * Raised when an administrative reset meets a factor whose second step is hard-locked and the caller did not confirm
 * that explicitly. A lock means somebody entered ten wrong codes behind a correct password, so resetting it leaves the
 * account to whoever holds that password: the caller is asked to say so in so many words (owner, 2026-11-30).
 *
 * A {@see Conflict} (409) on the existing marker: the request is well-formed and authorized but collides with the
 * factor's state. It is decided under the factor's row lock, after the caller's own proof, so it answers only a caller
 * who proved the password and is never an oracle on the target's lock to anyone else.
 */
final class LockedSecondFactorResetUnconfirmed extends DomainException implements Conflict
{
    public static function forIdentity(string $userId): self
    {
        return new self(
            type: 'second-factor-locked-confirmation-required',
            title: 'The second factor is locked; confirm the reset explicitly.',
            context: ['userId' => $userId],
        );
    }
}
