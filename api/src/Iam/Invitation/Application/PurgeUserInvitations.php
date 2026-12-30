<?php

declare(strict_types=1);

namespace Erpify\Iam\Invitation\Application;

use Erpify\Iam\Invitation\Domain\Repository\InvitationRepository;
use Erpify\Shared\Tenancy\Application\TenantContext;
use Erpify\Shared\Uuid\Domain\Uuid;
use SensitiveParameter;

/**
 * Hard-deletes invitations, by the person they name or by the address they are for: the published seam through which
 * another context ends them without learning how they are kept. `iam_invitation.invited_user_id` is a plain id with no
 * constraint behind it, so deleting an identity cascades nowhere; and an accepted invitation keeps the id for good.
 *
 * It runs directed through the repository, so when the caller wraps it in a transaction — the erasure does — the
 * DELETE joins that unit of work and rolls back with it. It emits no event: the invitation's observability is its
 * domain events during its own lifecycle, and a subject being forgotten is not one of them.
 *
 * An address arrives in its canonical spelling, and whoever passes one holds it.
 */
final readonly class PurgeUserInvitations
{
    public function __construct(
        private InvitationRepository $invitations,
        private TenantContext $tenant,
    ) {
    }

    /**
     * Those that name the person: the ones they accepted, or the pending one a register shows by that id.
     *
     * @param string|null $organizationId the one organization whose invitations go, instead of every one's
     */
    public function purge(string $userId, ?string $organizationId = null): int
    {
        Uuid::ensure($userId);

        return $this->invitations->deleteAllForInvitedUser($userId, $organizationId);
    }

    /**
     * The address of the pending invitation that a register shows by this id, whichever organization sent it, for
     * whoever was given the id and has to hold the address before ending anything.
     */
    public function pendingAddressShownBy(string $userId): ?string
    {
        Uuid::ensure($userId);

        return $this->invitations->pendingAddressShownAnywhereBy($userId);
    }

    /** The one the organization in context has pending for the address. */
    public function purgePendingTo(#[SensitiveParameter] string $address): int
    {
        return $this->invitations->deletePendingTo($this->tenant->organizationId(), $address);
    }

    /** The pending ones to the address, whichever organization sent them. */
    public function purgeEveryPendingTo(#[SensitiveParameter] string $address): int
    {
        return $this->invitations->deleteEveryPendingTo($address);
    }
}
