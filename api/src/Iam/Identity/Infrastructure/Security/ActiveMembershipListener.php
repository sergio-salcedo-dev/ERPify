<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Security;

use Doctrine\DBAL\Exception as DbalException;
use Erpify\Iam\Session\Domain\Entity\Session;
use Erpify\Iam\Session\Domain\Exception\SessionNoLongerActive;
use Erpify\Iam\Session\Domain\Exception\SessionStoreUnavailable;
use Erpify\Iam\Session\Infrastructure\Security\AdmittedTenantListener;
use Erpify\Iam\Session\Infrastructure\Security\PreIdentityRoutes;
use Erpify\Iam\Session\Infrastructure\Security\SessionAdmissionGate;
use Erpify\Organization\Membership\Application\FindMembershipStanding;
use Erpify\Organization\Membership\Domain\MembershipStanding;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Reads, on every admitted request, what the person signed in is in the organization of their session, and binds it
 * ({@see ActiveMembership}). So a role taken away, a suspension or a removal is true on the very next request, whatever
 * became of the sessions.
 *
 * It runs right after the organization is known and before the controller. It is a statement of its own because the
 * session is found by its id and says which organization to read, so the one cannot be asked before the other has
 * answered.
 *
 * Somebody who is not a member any more, or is suspended, is answered as a session that ended is, and by the same
 * refusal ({@see SessionAdmissionGate::refuse()}). A read that fails is a 503, never a request without roles.
 *
 * The routes of {@see PreIdentityRoutes} are left out: they prove an identity by themselves and act for no
 * organization, so a cookie that opens nothing must not keep its owner from signing in.
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: self::PRIORITY)]
final readonly class ActiveMembershipListener
{
    public const int PRIORITY = AdmittedTenantListener::REQUEST_PRIORITY - 1;

    public function __construct(private FindMembershipStanding $memberships)
    {
    }

    /**
     * @throws SessionNoLongerActive   when the person is not an active member of the session's organization (401)
     * @throws SessionStoreUnavailable when the membership cannot be read (503)
     */
    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $session = SessionAdmissionGate::admittedSession($request);

        if (
            !$session instanceof Session
            || \in_array($request->attributes->get('_route'), PreIdentityRoutes::NAMES, true)
        ) {
            return;
        }

        try {
            $standings = $this->memberships->allOf($session->userId());
        } catch (DbalException $exception) {
            throw SessionStoreUnavailable::storeUnreachable($exception);
        }

        $standing = $standings[\strtolower($session->organizationId())] ?? null;

        if (!$standing instanceof MembershipStanding || !$standing->isActive()) {
            SessionAdmissionGate::refuse($request);
        }

        $workable = \array_filter($standings, static fn (MembershipStanding $held): bool => $held->isActive());

        ActiveMembership::bind($request, $session->userId(), $standing, \count($workable) > 1);
    }
}
