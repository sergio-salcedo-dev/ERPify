<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\Email;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Iam\Invitation\Application\PurgeUserInvitations;

/**
 * The invitations of a person being erased: the ones they accepted, which name them, and the pending ones to their
 * address, which name nobody.
 *
 * **Whose pending ones go depends on who asks.** The operator acts for the person, and takes them all. An
 * administrator acts for one organization and takes that one's: another organization's invitation is not theirs to end,
 * and they are not told that it exists.
 *
 * It holds the address before any row, as whoever sends or accepts an invitation does, and that is what makes the
 * answer final: an acceptance in flight commits first and is seen by what follows, or finds its invitation gone. The
 * address is read without a lock, and it is the person's for good, since nothing changes it.
 */
final readonly class EraseSubjectInvitations
{
    public function __construct(
        private UserRepository $users,
        private IdentityAddressLock $addressLock,
        private PurgeUserInvitations $invitations,
        private AccountActPolicy $accountActs,
    ) {
    }

    /**
     * MUST run inside the transaction of the erasure, before it takes any row.
     *
     * @return int how many invitations went
     */
    public function erase(string $subjectId): int
    {
        $user = $this->users->findById($subjectId);

        if (!$user instanceof User) {
            return $this->invitations->purge($subjectId);
        }

        $address = Email::from($user->email());
        $this->addressLock->hold($address);

        return $this->invitations->purge($subjectId) + ($this->accountActs->isTheOperator()
            ? $this->invitations->purgeEveryPendingTo($address->toString())
            : $this->invitations->purgePendingTo($address->toString()));
    }
}
