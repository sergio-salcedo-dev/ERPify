<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Infrastructure\Security;

use Closure;
use Erpify\Iam\Identity\Infrastructure\Security\ActiveMembership;
use Erpify\Iam\Identity\Infrastructure\Security\ActiveMembershipListener;
use Erpify\Iam\Session\Domain\Exception\SessionNoLongerActive;
use Erpify\Iam\Session\Domain\Exception\SessionStoreUnavailable;
use Erpify\Iam\Session\Infrastructure\Security\PreIdentityRoutes;
use Erpify\Iam\Session\Infrastructure\Security\SessionAdmissionGate;
use Erpify\Organization\Membership\Application\FindMembershipStanding;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Tests\Unit\Iam\Session\Domain\Entity\Mother\SessionMother;
use Erpify\Tests\Unit\Iam\Session\Infrastructure\Persistence\Doctrine\Fixtures\DbalStoreFailure;
use Erpify\Tests\Unit\Organization\Membership\Application\InMemoryMembershipRepository;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * What the person signed in is, asked again on every request they make.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(ActiveMembershipListener::class)]
final class ActiveMembershipListenerTest extends TestCase
{
    private InMemoryMembershipRepository $memberships;

    #[Override]
    protected function setUp(): void
    {
        $this->memberships = new InMemoryMembershipRepository();
    }

    #[Test]
    public function theRolesHeldNowAreBoundToTheRequest(): void
    {
        $this->memberships->join(SessionMother::DEFAULT_USER_ID, SessionMother::DEFAULT_ORG_ID, Role::EDITOR);
        $request = $this->admitted();

        $this->listen($request);

        $this->assertSame(['EDITOR'], $this->boundRoles($request));
    }

    /**
     * @param Closure(InMemoryMembershipRepository): void $arrange
     */
    #[Test]
    #[DataProvider('provideWhoeverMayNotWorkInTheSessionsOrganizationIsSignedOutCases')]
    public function whoeverMayNotWorkInTheSessionsOrganizationIsSignedOut(Closure $arrange): void
    {
        $arrange($this->memberships);
        $request = $this->admitted();
        $request->getSession()->set('something', 'kept');

        try {
            $this->listen($request);
            $this->fail('The request was let through.');
        } catch (SessionNoLongerActive) {
            $this->assertFalse($request->getSession()->has('something'), 'the browser keeps a session that opens nothing');
            $this->assertSame([], $this->boundRoles($request));
        }
    }

    /**
     * @return iterable<string, array{Closure(InMemoryMembershipRepository): void}>
     */
    public static function provideWhoeverMayNotWorkInTheSessionsOrganizationIsSignedOutCases(): iterable
    {
        yield 'a member no more' => [static function (InMemoryMembershipRepository $memberships): void {
            unset($memberships);
        }];

        yield 'a member of another organization alone' => [
            static function (InMemoryMembershipRepository $memberships): void {
                $memberships->join(SessionMother::DEFAULT_USER_ID, '0190f500-0000-7000-8000-0000000000ff', Role::ADMIN);
            },
        ];

        yield 'suspended' => [static function (InMemoryMembershipRepository $memberships): void {
            $memberships
                ->join(SessionMother::DEFAULT_USER_ID, SessionMother::DEFAULT_ORG_ID, Role::ADMIN)
                ->suspend()
            ;
        }];
    }

    /**
     * Going on without roles would read as "you may not", which is an answer about the person and not about the store.
     */
    #[Test]
    public function aReadThatFailsRefusesTheRequestAsUnavailable(): void
    {
        $this->memberships->unreadable = new DbalStoreFailure('the connection is gone');

        $this->expectException(SessionStoreUnavailable::class);

        $this->listen($this->admitted());
    }

    #[Test]
    public function aRouteThatProvesAnIdentityByItselfIsLeftAlone(): void
    {
        $request = $this->admitted();
        $request->attributes->set('_route', PreIdentityRoutes::NAMES[0]);

        $this->listen($request);

        $this->assertSame([], $this->boundRoles($request));
    }

    #[Test]
    public function nothingIsAskedOfAnAnonymousRequestNorOfASubRequest(): void
    {
        $anonymous = new Request();
        $this->listen($anonymous);
        $this->assertSame([], $this->boundRoles($anonymous));

        $inner = $this->admitted();
        $this->listen($inner, type: HttpKernelInterface::SUB_REQUEST);
        $this->assertSame([], $this->boundRoles($inner));
    }

    private function admitted(): Request
    {
        $request = new Request();
        $request->setSession(new HttpSession(new MockArraySessionStorage()));
        $request->attributes->set(SessionAdmissionGate::ADMITTED_SESSION_ATTRIBUTE, SessionMother::active());

        return $request;
    }

    private function listen(Request $request, int $type = HttpKernelInterface::MAIN_REQUEST): void
    {
        (new ActiveMembershipListener(new FindMembershipStanding($this->memberships)))(
            new RequestEvent($this->createStub(HttpKernelInterface::class), $request, $type),
        );
    }

    /**
     * @return list<string>
     */
    private function boundRoles(Request $request): array
    {
        $requests = new RequestStack([$request]);

        return (new ActiveMembership($requests))->rolesOf(SessionMother::DEFAULT_USER_ID);
    }
}
