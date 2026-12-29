<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Security;

use Erpify\Iam\Session\Domain\Entity\Session;
use Erpify\Iam\Session\Domain\Exception\ActiveMembershipChanged;
use Erpify\Iam\Session\Domain\SessionId;
use Erpify\Iam\Session\Domain\SessionTag;
use Erpify\Iam\Session\Infrastructure\Security\SessionAdmissionGate;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authorization\Voter\AuthenticatedVoter;
use Symfony\Component\Security\Http\AccessMapInterface;

/**
 * Keeps a page that was drawn for one session from acting in another. Two tabs share one cookie: one of them changes
 * the organization, and what the other still shows, and would save, is of the organization left behind.
 *
 * A page sends the tag of the session it was drawn for ({@see SessionTag}), and one that is not the current session's
 * is refused before the controller, a read as well as a write. The tag is compared and never used to choose anything:
 * the session alone decides whose data is read and written, so this protects a person from a mistake and stops no
 * attacker.
 *
 * **Without a tag**, a request that writes is refused to somebody who may work in several organizations and admitted to
 * everybody else, for whom there is no other organization to write into: a page opened before the client knew of this,
 * or a script. Reads without one are admitted, because the browser makes some by itself and can add no header to them:
 * the pictures of a page and a file opened by its link. None of those writes.
 *
 * **What the firewall serves to anybody is left out**, as its access map says it: a sign-in, an invitation, a reset.
 * They act for whoever proves something in the request, not for whoever the browser is signed in as, and their pages
 * hold the token of a link, which a reload would lose.
 *
 * Two more routes are left out by name. Signing out ends the session
 * of the browser whichever it is: refused, somebody who meant to leave would still be signed in. And a change of
 * organization names where to go and not where it is: of two tabs that ask, the last one wins, and the membership it
 * names has to be the person's own whatever the page believes. No other is, and least of all the one that tells a page
 * its tag (`GET /me`): a page of the organization left behind would learn the new tag there and go on to write what it
 * shows into the new one.
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: self::PRIORITY)]
final readonly class StalePageGuard
{
    public const int PRIORITY = ActiveMembershipListener::PRIORITY - 1;

    public const array ROUTES_LEFT_OUT = ['iam_revoke_current_session', 'iam_switch_organization'];

    public function __construct(
        #[Autowire(service: 'security.access_map')]
        private AccessMapInterface $accessMap,
    ) {
    }

    public function __invoke(RequestEvent $event): void
    {
        $request = $event->getRequest();
        $session = SessionAdmissionGate::admittedSession($request);

        if (
            !$event->isMainRequest()
            || !$session instanceof Session
            || !ActiveMembership::isBoundTo($request)
            || $this->isLeftOut($request)
        ) {
            return;
        }

        if (!$this->isOfThePage($request, $session)) {
            throw new ActiveMembershipChanged();
        }
    }

    private function isLeftOut(Request $request): bool
    {
        return \in_array($request->attributes->get('_route'), self::ROUTES_LEFT_OUT, true)
            || \in_array(AuthenticatedVoter::PUBLIC_ACCESS, $this->accessMap->getPatterns($request)[0] ?? [], true);
    }

    private function isOfThePage(Request $request, Session $session): bool
    {
        $sent = $request->headers->get(SessionTagHeader::NAME);

        if (null === $sent) {
            return $request->isMethodSafe() || !ActiveMembership::worksElsewhere($request);
        }

        return \hash_equals(SessionTag::of(SessionId::fromString((string) $session->getId())), $sent);
    }
}
