<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\Email;
use SensitiveParameter;

/**
 * Holds an address, whether or not an identity has it yet, so that two invitations to it are decided one after the
 * other. Without it both would read that nobody has the address, and the one that loses the unique index would answer
 * a conflict that says somebody else has just invited the same person.
 */
interface IdentityAddressLock
{
    /**
     * MUST run inside a transaction, which holds it to its end, and before the address is looked up.
     */
    public function hold(#[SensitiveParameter] Email $email): void;
}
