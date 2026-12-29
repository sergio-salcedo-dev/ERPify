<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Security;

/**
 * What became of the re-login that follows a credential replaced for good ({@see ReauthenticateDeviceBestEffort}).
 */
enum ReauthenticationOutcome
{
    case SignedIn;

    /** An ordinary refusal the person is owed: waiting, or asking again, never opens the session. */
    case AccessSuspended;

    /** Contained and logged; the caller answers as if signed in, and the client finds out by asking who it is. */
    case Failed;
}
