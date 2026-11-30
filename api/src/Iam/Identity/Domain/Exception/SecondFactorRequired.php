<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Domain\Exception;

use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;
use Erpify\Shared\ErrorContract\Domain\Exception\Unauthenticated;
use Erpify\Shared\Monitoring\Domain\RoutineOutcome;

/**
 * The credential a pre-session flow presented was right, and the identity has an enabled second factor, but the
 * request carried no code: the client repeats the same request with the code its owner's authenticator shows.
 *
 * Reachable only behind the credential it follows — a correct password at sign-in, a live reset link, a live
 * recovery secret — so it tells nothing to anyone who does not already hold that credential, exactly as the 204 a
 * correct password earns tells them nothing more. Nothing is spent on this answer: no session, no link, no secret,
 * no code budget and no count against the factor.
 *
 * An {@see Unauthenticated} marker with a `type` of its own (the shape `SessionNoLongerActive` takes), so the
 * client can route to the code step; and a {@see RoutineOutcome}, because every sign-in of a person who enabled the
 * factor raises it once while a hostile holder of the password raises the identical exception, so its volume tracks
 * normal use and an issue built on it could never alert. The refused CODE is the security signal, and it stays
 * reported ({@see SecondStepRefused}).
 */
final class SecondFactorRequired extends DomainException implements Unauthenticated, RoutineOutcome
{
    public const string TYPE = 'second-factor-required';

    public function __construct()
    {
        parent::__construct(
            type: self::TYPE,
            title: 'A verification code from your authenticator app is required.',
        );
    }
}
