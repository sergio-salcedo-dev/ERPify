<?php

declare(strict_types=1);

namespace Erpify\Backoffice\BankAccount\Application;

/**
 * How the id given to an erasure stands with the organization the erasure is for.
 */
enum SubjectStanding
{
    /** The organization holds the live record, or the live key of an account of its own that is gone. */
    case ToErase;

    /** The organization held the account, and neither its record nor its key is left: a repeated erasure. */
    case NothingLeft;

    /**
     * No account of the organization ever had this id. It is the one answer both for another organization's account and
     * for an id that names nothing, so asking tells nobody which.
     */
    case NeverHeld;

    /**
     * There is a live key and no event says whose account it sealed. Destroying it on anybody's word could shred
     * another organization's data, so a person has to find out first.
     */
    case KeyWithoutOwner;

    /**
     * The key was destroyed already and no event says whose account it sealed. Nothing is left to erase, and nothing
     * says that this organization held it.
     */
    case KeyAlreadyDestroyed;
}
