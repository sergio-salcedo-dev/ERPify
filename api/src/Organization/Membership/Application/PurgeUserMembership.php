<?php

declare(strict_types=1);

namespace Erpify\Organization\Membership\Application;

use Erpify\Organization\Membership\Domain\Repository\MembershipRepository;
use Erpify\Shared\Uuid\Domain\Uuid;

/**
 * Hard-deletes the user's membership — the published seam for the two acts that end a belonging: a GDPR identity
 * erasure, so the link that brought the person into the organization does not outlive them, and the revocation of
 * an invitation nobody accepted, so a person who never joined is not a member. `membership.user_id` is an id with
 * no constraint behind it — the reference crosses a bounded context, so integrity is by id — and nothing in the
 * schema references `identity_user`, so deleting that row cascades nowhere and leaves this one pointing at an id
 * that no longer resolves.
 *
 * It runs directed through the repository, so when the caller wraps it in a transaction — both do — the DELETE
 * joins that unit of work and rolls back with it. It emits no event: a membership is a pure link, and what ended it
 * is already recorded by the caller, as the erasure's evidence or as the withdrawal of the identity.
 */
final readonly class PurgeUserMembership
{
    public function __construct(
        private MembershipRepository $memberships,
    ) {
    }

    /**
     * @param string|null $organizationId the one organization the person leaves, instead of every one's
     */
    public function purge(string $userId, ?string $organizationId = null): int
    {
        Uuid::ensure($userId);

        return $this->memberships->deleteAllForUser($userId, $organizationId);
    }
}
