<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Http;

use Erpify\Iam\Identity\Application\Resource\ActiveSessionView;
use Erpify\Iam\Identity\Application\Resource\MembershipResource;
use Erpify\Iam\Identity\Infrastructure\Security\OrganizationChoice;
use Erpify\Iam\Session\Domain\SessionTag;
use Erpify\Iam\Session\Infrastructure\Security\AdmittedSessionProvider;
use Erpify\Organization\Membership\Application\HeldMembership;
use Erpify\Organization\Membership\Application\PersonMemberships;
use Symfony\Component\HttpFoundation\Request;

/**
 * Reads, for the person signed in, what their session is and where else they may work. A membership that is suspended is
 * left out: a switch to it is refused, so the page has nothing to offer.
 */
final readonly class ActiveSessionViewFactory
{
    public function __construct(
        private AdmittedSessionProvider $admittedSession,
        private PersonMemberships $memberships,
    ) {
    }

    public function of(Request $request): ActiveSessionView
    {
        $current = $this->admittedSession->requireAdmitted($request);
        $active = \array_values(\array_filter(
            $this->memberships->of($current->userId()),
            static fn (HeldMembership $held): bool => $held->isActive(),
        ));

        return new ActiveSessionView(
            memberships: \array_map(
                static fn (HeldMembership $held): MembershipResource => new MembershipResource(
                    id: $held->id,
                    organizationName: $held->organizationName,
                    active: $held->isOf($current->session->organizationId()),
                ),
                $active,
            ),
            chooseOrganization: \count($active) > 1 && OrganizationChoice::isOwed($request),
            sessionTag: SessionTag::of($current->id),
        );
    }
}
