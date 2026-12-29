<?php

declare(strict_types=1);

namespace Erpify\Iam\Session\Domain;

/**
 * What a page repeats on its requests so that the server can tell whether the browser's session is still the one the
 * page was drawn for.
 *
 * It is no secret: it opens nothing, and whoever sends it is admitted by the cookie alone. It is a digest of the id of
 * one session, so it changes at every sign-in and at every change of organization, and in a log it says that two requests
 * came from one session and nothing about whose. Nobody computes it without the id, which is random enough not to be
 * guessed, and nobody gets the id back from it.
 */
final class SessionTag
{
    /** Half a digest: 64 bits tell apart the few sessions one browser ever has. */
    private const int LENGTH = 16;

    public static function of(SessionId $sessionId): string
    {
        return \substr(\hash('sha256', \strtolower($sessionId->toString())), 0, self::LENGTH);
    }
}
