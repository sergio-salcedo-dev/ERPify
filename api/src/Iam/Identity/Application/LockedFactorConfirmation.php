<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

/**
 * Whether whoever resets another identity's factor has confirmed, explicitly, that the factor's second step is locked
 * (owner, 2026-11-30). A hard lock means somebody entered ten wrong codes behind a correct password, so resetting a
 * locked factor leaves the account to that password: it happens only when asked for in so many words, and the owner
 * is told to change the password at once.
 */
enum LockedFactorConfirmation
{
    case Given;
    case Withheld;
}
