<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Erpify\Iam\Identity\Infrastructure\Security\ActiveMembership;
use Erpify\Iam\Identity\Infrastructure\Security\SessionTagHeader;
use Erpify\Iam\Identity\Infrastructure\Security\StalePageGuard;
use Erpify\Iam\Session\Domain\Exception\ActiveMembershipChanged;
use Erpify\Iam\Session\Infrastructure\Security\SessionAdmissionGate;
use Erpify\Organization\Membership\Domain\Enum\MembershipStatus;
use Erpify\Organization\Membership\Domain\MembershipStanding;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Unit\Iam\Session\Domain\Entity\Mother\SessionMother;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouterInterface;

/**
 * Which routes a page of another session may still ask for, over every route the application declares and the access
 * map the firewall reads.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the request as the listeners before this one leave it
 */
#[CoversClass(StalePageGuard::class)]
final class StalePageGuardRoutesFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;

    /** What the firewall serves to anybody, and the two that are named. */
    private const array SERVED = [
        'frontoffice_health',
        'iam_invitation_accept',
        'iam_revoke_current_session',
        'iam_switch_organization',
        'identity_forgot_password',
        'identity_login',
        'identity_redeem_recovery_secret',
        'identity_reset_password',
    ];

    #[Test]
    public function onlyWhatIsServedToAnybodyAndTwoMoreAreServedToAPageOfAnotherSession(): void
    {
        self::bootKernel();
        $served = [];
        $asked = 0;

        foreach ($this->service(RouterInterface::class)->getRouteCollection() as $name => $route) {
            $path = $route->getPath();

            if (!\str_starts_with($path, '/api/v1/') || \str_starts_with($path, '/api/v1/dev/')) {
                continue;
            }

            ++$asked;

            if ($this->isServed($name, $route)) {
                $served[] = $name;
            }
        }

        \sort($served);
        $this->assertGreaterThan(50, $asked, 'the routes were not found');
        $this->assertSame(self::SERVED, $served);
    }

    private function isServed(string $name, Route $route): bool
    {
        $request = Request::create($route->getPath(), $route->getMethods()[0] ?? 'GET');
        $request->attributes->set('_route', $name);
        $request->attributes->set(SessionAdmissionGate::ADMITTED_SESSION_ATTRIBUTE, SessionMother::active());
        $request->headers->set(SessionTagHeader::NAME, 'of-another-session');
        ActiveMembership::bind(
            $request,
            SessionMother::DEFAULT_USER_ID,
            new MembershipStanding(MembershipStatus::ACTIVE, [Role::VIEWER]),
            false,
        );

        try {
            $this->service(StalePageGuard::class)(new RequestEvent(
                $this->createStub(HttpKernelInterface::class),
                $request,
                HttpKernelInterface::MAIN_REQUEST,
            ));
        } catch (ActiveMembershipChanged) {
            return false;
        }

        return true;
    }
}
