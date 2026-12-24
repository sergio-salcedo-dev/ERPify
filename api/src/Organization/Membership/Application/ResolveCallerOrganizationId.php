<?php

declare(strict_types=1);

namespace Erpify\Organization\Membership\Application;

use Erpify\Organization\Membership\Domain\Exception\CallerOrganizationNotFound;
use Erpify\Organization\Membership\Domain\Exception\MembershipCardinalityViolated;

/**
 * Resolves the organization a read is scoped to from the identity asking for it. It is the one place the
 * organization read surface decides what a caller with no membership means — a 404 — so every route of that
 * surface answers the same way, and it resolves through {@see FindUserOrganizationId} like every other reader
 * of the user↔organization link.
 *
 * Distinct from that seam on purpose: {@see FindUserOrganizationId} hands an absent link back as `null` for
 * the caller to interpret, which is right for session minting and wrong for a read whose every caller would
 * otherwise repeat the same refusal.
 */
final readonly class ResolveCallerOrganizationId
{
    public function __construct(private FindUserOrganizationId $findUserOrganizationId)
    {
    }

    /**
     * @throws CallerOrganizationNotFound    when the caller has no membership (404)
     * @throws MembershipCardinalityViolated when the caller resolves to more than one membership (500)
     */
    public function of(string $callerId): string
    {
        return $this->findUserOrganizationId->of($callerId) ?? throw CallerOrganizationNotFound::create();
    }
}
