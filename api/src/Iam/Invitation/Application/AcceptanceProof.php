<?php

declare(strict_types=1);

namespace Erpify\Iam\Invitation\Application;

use Closure;
use Erpify\Iam\Identity\Application\SecondStep;
use Erpify\Iam\Identity\Domain\HashedPassword;

/**
 * What whoever opened the link sent with it: a password to begin with, or the credentials of the account they say they
 * have. One or the other, and never both, because which one is owed depends on who holds the address and only one of
 * the two may be used.
 *
 * Each arrives as work still to be done, so that a dead link never costs the derivation of a key.
 */
final readonly class AcceptanceProof
{
    /**
     * @param (Closure(): HashedPassword)|null   $newPassword
     * @param (Closure(string): SecondStep)|null $account
     */
    private function __construct(public ?Closure $newPassword, public ?Closure $account)
    {
    }

    /**
     * @param Closure(): HashedPassword $hash derives the key of the password submitted
     */
    public static function withNewPassword(Closure $hash): self
    {
        return new self($hash, null);
    }

    /**
     * @param Closure(string): SecondStep $prove proves the credentials submitted against the person with that id, and
     *                                           throws when they are not theirs
     */
    public static function ofAccount(Closure $prove): self
    {
        return new self(null, $prove);
    }
}
