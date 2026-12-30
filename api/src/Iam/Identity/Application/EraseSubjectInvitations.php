<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\Email;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Iam\Invitation\Application\PurgeUserInvitations;

/**
 * The invitations of a person being erased: the ones they accepted, which name them, and the pending ones to their
 * address, which name nobody.
 * An id that names no person may be the one a pending invitation is shown by, and its address is the one
 * that counts then.
 *
 * **Whose pending ones go depends on whom the act is for.** For no organization it is for the person, and takes them
 * all. An organization takes its own, whoever acts for it: another one's invitation is not its to end, and outlives the
 * account, because it is to an address and names nobody.
 *
 * It holds the address before any row, as whoever sends or accepts an invitation does, and that is what makes the
 * answer final: an acceptance in flight commits first and is seen by what follows, or finds its invitation gone. The
 * address is read without a lock, and it is the person's or the invitation's for good, since nothing changes it.
 */
final readonly class EraseSubjectInvitations
{
    public function __construct(
        private UserRepository $users,
        private IdentityAddressLock $addressLock,
        private PurgeUserInvitations $invitations,
    ) {
    }

    /**
     * MUST run inside the transaction of the erasure, before it takes any row.
     *
     * @param string|null $organizationId the organization in context, or `null` when the act is for none
     */
    public function erase(string $subjectId, ?string $organizationId): ErasedRows
    {
        $address = $this->addressOf($subjectId);

        if (!$address instanceof Email) {
            return $this->purge($subjectId, $organizationId);
        }

        $this->addressLock->hold($address);

        return $this->purge($subjectId, $organizationId)->with(null === $organizationId
            ? $this->invitations->purgeEveryPendingTo($address->toString())
            : $this->invitations->purgePendingTo($address->toString()));
    }

    private function purge(string $subjectId, ?string $organizationId): ErasedRows
    {
        return ErasedRows::countedBy(
            fn (?string $of): int => $this->invitations->purge($subjectId, $of),
            $organizationId,
        );
    }

    /**
     * The person's, or that of the pending invitation the id shows when it names no person.
     */
    private function addressOf(string $subjectId): ?Email
    {
        $address = $this->users->findById($subjectId)?->email()
            ?? $this->invitations->pendingAddressShownBy($subjectId);

        return null === $address ? null : Email::stored($address);
    }
}
