<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\Email;
use Erpify\Iam\Identity\Domain\Entity\ErasureResweep;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Organization\Membership\Application\OrganizationMembers;

/**
 * Whether the subject of a scheduled re-sweep is somebody again where it would look, so that sweeping would take from
 * a live person what is theirs.
 *
 * After the erasure of an account it is an identity under the erased id, which a fixture or a seed with fixed ids
 * creates. After somebody left an organization the identity is there all along, and what counts is whether that
 * organization has them again as a member. One that has only invited their address does not have them, since the
 * invitation names nobody.
 */
final readonly class ReturnedSubjects
{
    public function __construct(
        private UserRepository $users,
        private OrganizationMembers $members,
        private IdentityAddressLock $addressLock,
    ) {
    }

    /**
     * Ask it acting for the organization the sweep is of. Nothing is held, so somebody may be back a moment later.
     */
    public function include(ErasureResweep $scheduled): bool
    {
        $subjectId = $scheduled->subjectId();

        if (null === $scheduled->organizationId()) {
            return $this->users->findById($subjectId) instanceof User;
        }

        return $this->members->include($subjectId);
    }

    /**
     * Keeps the answer of {@see include()} true until the transaction it is called in ends: the address and
     * then the row that whoever admits somebody takes too. Signing in anywhere waits for the row.
     */
    public function hold(ErasureResweep $scheduled): void
    {
        $user = $this->users->findById($scheduled->subjectId());

        if (!$user instanceof User) {
            return;
        }

        $this->addressLock->hold(Email::stored($user->email()));
        $this->users->findByIdForUpdate($scheduled->subjectId());
    }
}
