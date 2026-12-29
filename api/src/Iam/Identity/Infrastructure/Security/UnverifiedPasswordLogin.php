<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Security;

use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;

/**
 * A login that presents a password nobody has checked yet: the one a refusal has to answer before the check, because an
 * answer given after it confirms a guess. A passport that verifies no password guesses nothing.
 */
final readonly class UnverifiedPasswordLogin
{
    public static function user(CheckPassportEvent $event): ?SecurityUser
    {
        $passport = $event->getPassport();
        $credentials = $passport->getBadge(PasswordCredentials::class);

        if (!$credentials instanceof PasswordCredentials || $credentials->isResolved()) {
            return null;
        }

        $user = $passport->getUser();

        return $user instanceof SecurityUser ? $user : null;
    }
}
