<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Infrastructure\Security;

use Erpify\Iam\Identity\Infrastructure\Security\ActiveMembership;
use Erpify\Iam\Identity\Infrastructure\Security\SessionTagHeader;
use Erpify\Iam\Identity\Infrastructure\Security\StalePageGuard;
use Erpify\Iam\Session\Domain\Exception\ActiveMembershipChanged;
use Erpify\Iam\Session\Domain\SessionId;
use Erpify\Iam\Session\Domain\SessionTag;
use Erpify\Iam\Session\Infrastructure\Security\SessionAdmissionGate;
use Erpify\Organization\Membership\Domain\Enum\MembershipStatus;
use Erpify\Organization\Membership\Domain\MembershipStanding;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Tests\Unit\Iam\Session\Domain\Entity\Mother\SessionMother;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Http\AccessMap;

/**
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") a request as three listeners leave it
 */
#[CoversClass(StalePageGuard::class)]
final class StalePageGuardTest extends TestCase
{
    #[DataProvider('provideARequestOfThePageOfThisSessionGoesOnCases')]
    public function testARequestOfThePageOfThisSessionGoesOn(string $method, ?string $tag, bool $worksElsewhere): void
    {
        $this->expectNotToPerformAssertions();

        $this->guard($this->request($method, $tag, $worksElsewhere));
    }

    /**
     * @return iterable<string, array{string, ?string, bool}>
     */
    public static function provideARequestOfThePageOfThisSessionGoesOnCases(): iterable
    {
        yield 'it writes with the tag' => ['POST', self::tag(), true];
        yield 'it reads with the tag' => ['GET', self::tag(), true];
        yield 'a picture, asked for by the browser' => ['GET', null, true];
        yield 'a page that knows no tag, of somebody of one organization' => ['POST', null, false];
    }

    #[DataProvider('provideARequestOfAPageOfAnotherSessionIsRefusedCases')]
    public function testARequestOfAPageOfAnotherSessionIsRefused(
        string $method,
        ?string $tag,
        bool $worksElsewhere,
    ): void {
        $this->expectException(ActiveMembershipChanged::class);

        $this->guard($this->request($method, $tag, $worksElsewhere));
    }

    /**
     * @return iterable<string, array{string, ?string, bool}>
     */
    public static function provideARequestOfAPageOfAnotherSessionIsRefusedCases(): iterable
    {
        $another = SessionTag::of(SessionId::generate());

        yield 'it writes' => ['PATCH', $another, true];
        yield 'it reads' => ['GET', $another, true];
        yield 'it writes, of somebody of one organization' => ['DELETE', $another, false];
        yield 'it writes with an empty tag' => ['PUT', '', false];
        yield 'it writes and says nothing, of somebody of several' => ['POST', null, true];
    }

    public function testSigningOutAndChangingOrganizationAreNeverRefused(): void
    {
        $this->expectNotToPerformAssertions();

        foreach (StalePageGuard::ROUTES_LEFT_OUT as $route) {
            $request = $this->request('POST', 'of-another-session', true);
            $request->attributes->set('_route', $route);
            $this->guard($request);
        }
    }

    /**
     * `GET /me` answers the tag. Served to a page of the organization left behind, it would teach it the new one, and
     * that page would go on to write what it shows into the other organization.
     */
    public function testTheRequestThatTellsAPageItsTagIsRefusedToo(): void
    {
        $request = $this->request('GET', 'of-another-session', true);
        $request->attributes->set('_route', 'iam_me');

        $this->assertNotContains('iam_me', StalePageGuard::ROUTES_LEFT_OUT);
        $this->expectException(ActiveMembershipChanged::class);
        $this->guard($request);
    }

    public function testWhatNoMemberSessionAdmittedIsLeftAlone(): void
    {
        $this->expectNotToPerformAssertions();

        $anonymous = Request::create('/api/v1/x', 'POST');
        $anonymous->headers->set(SessionTagHeader::NAME, 'anything');
        $this->guard($anonymous);

        $unbound = Request::create('/api/v1/x', 'POST');
        $unbound->headers->set(SessionTagHeader::NAME, 'anything');
        $unbound->attributes->set(SessionAdmissionGate::ADMITTED_SESSION_ATTRIBUTE, SessionMother::active());
        $this->guard($unbound);

        $this->guard($this->request('POST', 'anything', true), HttpKernelInterface::SUB_REQUEST);
    }

    private static function tag(): string
    {
        return SessionTag::of(SessionId::fromString(SessionMother::DEFAULT_ID));
    }

    private function request(string $method, ?string $tag, bool $worksElsewhere): Request
    {
        $request = Request::create('/api/v1/x', $method);
        $request->attributes->set(SessionAdmissionGate::ADMITTED_SESSION_ATTRIBUTE, SessionMother::active());
        ActiveMembership::bind(
            $request,
            SessionMother::DEFAULT_USER_ID,
            new MembershipStanding(MembershipStatus::ACTIVE, [Role::VIEWER]),
            $worksElsewhere,
        );

        if (null !== $tag) {
            $request->headers->set(SessionTagHeader::NAME, $tag);
        }

        return $request;
    }

    private function guard(Request $request, int $type = HttpKernelInterface::MAIN_REQUEST): void
    {
        $event = new RequestEvent($this->createStub(HttpKernelInterface::class), $request, $type);
        (new StalePageGuard(new AccessMap()))($event);
    }
}
