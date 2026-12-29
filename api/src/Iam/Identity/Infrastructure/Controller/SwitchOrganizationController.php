<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Controller;

use Erpify\Iam\Identity\Application\SwitchOrganization;
use Erpify\Iam\Identity\Infrastructure\Http\SwitchOrganizationRequest;
use Erpify\Iam\Session\Infrastructure\Security\AdmittedSessionProvider;
use Erpify\Iam\Session\Infrastructure\Security\SessionCookieLeavesOnPurpose;
use Erpify\Shared\Http\Infrastructure\StrictRequestPayload;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * `POST /sessions/switch-organization`: the person signed in goes on in another of their organizations. No
 * `#[IsGranted]`: whoever is signed in may choose among their own memberships, and any other id is a 404.
 *
 * Answers 204, with a new cookie when the organization changed. That also takes away the cookie of the realtime hub,
 * which named the feeds of the organization left behind
 * ({@see \Erpify\Iam\Session\Infrastructure\Security\RealtimeCookieListener}). Naming the organization the session is
 * already in changes nothing and answers 204 too: that is how somebody confirms where they were taken.
 */
#[Route('/sessions/switch-organization', name: 'iam_switch_organization', methods: ['POST'])]
final readonly class SwitchOrganizationController
{
    public function __construct(
        private AdmittedSessionProvider $admittedSession,
        private SwitchOrganization $switchOrganization,
    ) {
    }

    public function __invoke(#[StrictRequestPayload] SwitchOrganizationRequest $payload, Request $request): Response
    {
        $current = $this->admittedSession->requireAdmitted($request);
        $switched = $this->switchOrganization->to(
            $payload->membershipId,
            $current->id,
            $current->userId(),
            $current->session->organizationId(),
        );

        if ($switched) {
            SessionCookieLeavesOnPurpose::declare($request);
            $request->getSession()->migrate(true);
        }

        return new Response(status: Response::HTTP_NO_CONTENT);
    }
}
