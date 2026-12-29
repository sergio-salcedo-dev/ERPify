<?php

declare(strict_types=1);

namespace Erpify\Iam\Invitation\Application;

use Closure;
use Erpify\Iam\Identity\Application\SecondStep;
use Erpify\Iam\Identity\Domain\Exception\InvalidCurrentPassword;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Invitation\Domain\Exception\InvitationForExistingAccount;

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
     * @param Closure(?string): ((Closure(): HashedPassword)|SecondStep) $against
     */
    private function __construct(private Closure $against)
    {
    }

    /**
     * @param Closure(): HashedPassword $hash derives the key of the password submitted
     */
    public static function withNewPassword(Closure $hash): self
    {
        return new self(static fn (?string $accountId): Closure => null === $accountId
            ? $hash
            : throw new InvitationForExistingAccount());
    }

    /**
     * @param Closure(string): SecondStep $prove proves the credentials submitted against the person with that id, and
     *                                           throws when they are not theirs
     */
    public static function ofAccount(Closure $prove): self
    {
        return new self(
            static fn (?string $accountId): SecondStep => $prove($accountId ?? throw new InvalidCurrentPassword()),
        );
    }

    /**
     * Weighs what was sent against who holds the address.
     *
     * @param string|null $accountId the account the address belongs to, or `null` when it has none
     *
     * @throws InvitationForExistingAccount when a new password was sent and there is an account
     * @throws InvalidCurrentPassword       when an account's credentials were sent and there is none, the answer a
     *                                      wrong password gets
     *
     * @return (Closure(): HashedPassword)|SecondStep the password a newcomer begins with, not derived yet, or the
     *                                                account that proved itself
     */
    public function proveFor(?string $accountId): Closure|SecondStep
    {
        return ($this->against)($accountId);
    }
}
