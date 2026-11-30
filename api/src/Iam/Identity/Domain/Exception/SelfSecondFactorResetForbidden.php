<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Domain\Exception;

use Erpify\Shared\ErrorContract\Domain\Exception\Conflict;
use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;

/**
 * Raised when the acting administrator targets their own identity with the administrative second-factor reset.
 *
 * The reset removes a factor without any code of it, on the strength of the caller's password (and the caller's own
 * code). Pointed at oneself it would be the disable without the disable's proof: a stolen session plus a phished
 * password would strip the factor the owner turned on precisely so that those two are not enough. Turning one's own
 * factor off goes through `POST /me/second-factor/totp/disable`, which asks for a code of that factor.
 *
 * A {@see Conflict} (409), mirroring {@see SelfUnlockForbidden}: the request is well-formed and authorized but collides
 * with that invariant, reusing the existing marker. Off-request callers (the console's `system` actor, which carries
 * no id) can never trip it.
 */
final class SelfSecondFactorResetForbidden extends DomainException implements Conflict, SelfTargetedActForbidden
{
    public static function forActor(string $userId): self
    {
        return new self(
            type: 'self-second-factor-reset-forbidden',
            title: 'An administrator cannot reset their own second factor.',
            context: ['userId' => $userId],
        );
    }
}
