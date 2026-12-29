<?php

declare(strict_types=1);

namespace Erpify\Iam\Invitation\Infrastructure\Http;

use Erpify\Iam\Invitation\Application\RevokeInvitation;
use Erpify\Iam\Invitation\Domain\Exception\RevocableInvitationNotFound;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * `DELETE /api/v1/backoffice/users/{userId}/invitation` — the console lever that pulls a pending invitation
 * back, gated by `users.revokeInvitation`. It exists because revocation was reachable only from a container
 * shell: a rogue or mistaken invite otherwise sits at `status=INVITED, roles=[…]` with a live token for three
 * days, and {@see \Erpify\Iam\Invitation\Application\AcceptInvitation} never re-checks the inviter's standing.
 *
 * Keyed by the id of the row of the users register and not by the invitation's: that id is all the console holds, and
 * it is the same kind of id for a member and for a pending invitation.
 *
 * Nothing revocable — a member, an invitation that ended, an unknown id — is a 404
 * {@see RevocableInvitationNotFound} carried by the RFC 9457 pipeline; a malformed id is refused as a 400
 * `invalid-uuid` by the use case's `Uuid::ensure` before any lookup. Success leaves nothing to serialize, so
 * it answers `204 No Content`, and the row is in the register no more.
 */
#[Route('/users/{userId}/invitation', name: self::ROUTE_NAME, methods: ['DELETE'])]
#[IsGranted('users.revokeInvitation')]
final readonly class RevokeUserInvitationController
{
    public const string ROUTE_NAME = 'backoffice_user_invitation_revoke';

    public function __construct(private RevokeInvitation $revokeInvitation)
    {
    }

    public function __invoke(string $userId): Response
    {
        $this->revokeInvitation->revokeForInvitedUser($userId);

        return new Response(status: Response::HTTP_NO_CONTENT);
    }
}
