<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Infrastructure\Security;

use Doctrine\DBAL\Exception as DbalException;
use Erpify\Iam\Identity\Application\ChooseSignInOrganization;
use Erpify\Iam\Identity\Application\SecondStep;
use Erpify\Iam\Identity\Domain\Exception\AccountDeactivated;
use Erpify\Iam\Identity\Domain\Exception\AccountSuspended;
use Erpify\Iam\Identity\Domain\Exception\SecondStepRefused;
use Erpify\Iam\Identity\Infrastructure\Security\SecondStepLoginGate;
use Erpify\Iam\Identity\Infrastructure\Security\SecurityUser;
use Erpify\Iam\Identity\Infrastructure\Security\SessionMintingSuccessListener;
use Erpify\Iam\Identity\Infrastructure\Security\SessionTagHeader;
use Erpify\Iam\Session\Application\OrganizationsLastOpened;
use Erpify\Iam\Session\Application\StartSession;
use Erpify\Iam\Session\Domain\Entity\Session as LiveSession;
use Erpify\Iam\Session\Domain\Exception\SessionAdmissionUnresolvable;
use Erpify\Iam\Session\Domain\Exception\SessionStoreUnavailable;
use Erpify\Iam\Session\Domain\Exception\SessionSubjectNotAdmissible;
use Erpify\Iam\Session\Domain\Repository\SessionRepository;
use Erpify\Iam\Session\Domain\SessionId;
use Erpify\Iam\Session\Domain\SessionTag;
use Erpify\Iam\Session\Domain\SubjectAdmission;
use Erpify\Iam\Session\Infrastructure\Security\SessionAdmissionGate;
use Erpify\Organization\Membership\Application\HeldMembership;
use Erpify\Organization\Membership\Application\PersonMemberships;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Unit\Iam\Identity\Application\InMemoryTotpFactorRepository;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\TotpFactorMother;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use Erpify\Tests\Unit\Iam\Session\Application\InlineTransactionManager;
use Erpify\Tests\Unit\Iam\Session\Application\InMemorySessionRepository;
use Erpify\Tests\Unit\Iam\Session\Application\RecordingCurrentSessionReference;
use Erpify\Tests\Unit\Iam\Session\Application\RecordingEventBus;
use Erpify\Tests\Unit\Iam\Session\Application\RecordingSessionSubjectLock;
use Erpify\Tests\Unit\Iam\Session\Domain\Entity\Mother\SessionMother;
use Erpify\Tests\Unit\Organization\Membership\Application\HeldMembershipMother;
use Erpify\Tests\Unit\Organization\Membership\Application\HeldMemberships;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Throwable;

/**
 * Every failure of the minting drops the native session — the firewall would otherwise replay its token as an
 * admitted identity — and no `iam_session` row is written. What differs is the ANSWER, one per cause: a store
 * outage is the gate's 503, an identity with no organization is its own 500, and everything else propagates
 * exactly as raised.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") one test per failure the minting translates and per state of the
 *                                                second step it re-checks
 * @SuppressWarnings("PHPMD.TooManyMethods") the same tests and what they build
 */
#[CoversClass(SessionMintingSuccessListener::class)]
final class SessionMintingSuccessListenerTest extends TestCase
{
    /**
     * The key the firewall serialises the authenticated token under.
     */
    private const string TOKEN_KEY = '_security_main';

    private const string HERE = FixedTenantContext::ORGANIZATION_ID;

    private const string ELSEWHERE = FixedTenantContext::OTHER_ORGANIZATION_ID;

    private const string SOMEBODY_ELSE = '0190f500-0000-7000-8000-0000000000fe';

    private InMemorySessionRepository $sessions;

    private RecordingSessionSubjectLock $subjectLock;

    private Session $nativeSession;

    private InMemoryTotpFactorRepository $factors;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sessions = new InMemorySessionRepository();
        $this->subjectLock = new RecordingSessionSubjectLock();
        $this->factors = new InMemoryTotpFactorRepository();
        $this->nativeSession = new Session(new MockArraySessionStorage());
        $this->nativeSession->set(self::TOKEN_KEY, 'serialized-authenticated-token');
    }

    public function testMintsTheSessionInTheOrganizationTheMembershipNames(): void
    {
        $organizationId = Uuid::generate();

        $this->listener($this->memberOf($organizationId))($this->loginSuccess());

        $this->assertCount(1, $this->sessions->saved);
        $this->assertSame($organizationId, $this->opened()->organizationId());
        $this->assertTrue($this->nativeSession->has(self::TOKEN_KEY));
    }

    public function testAFirstSignInAmongSeveralOrganizationsOpensOneAndOwesTheChoice(): void
    {
        $this->signIn($this->memberOf(self::HERE, self::ELSEWHERE));

        $this->assertSame(self::HERE, $this->opened()->organizationId());
        $this->assertTrue($this->opened()->isChoiceOwed());
    }

    public function testASignInThatKnowsWhereToGoAsksNothing(): void
    {
        $this->sessions = new InMemorySessionRepository(
            SessionMother::active(userId: UserMother::DEFAULT_ID, organizationId: self::ELSEWHERE),
        );

        $this->signIn($this->memberOf(self::HERE, self::ELSEWHERE));

        $this->assertSame(self::ELSEWHERE, $this->opened()->organizationId());
        $this->assertFalse($this->opened()->isChoiceOwed());
    }

    /** Replacing a password signs the device in again, and that says nothing about where the person wants to work. */
    public function testRenewingASessionStaysInItsOrganizationAndLeavesTheChoiceOpen(): void
    {
        $request = $this->admittedIn(self::ELSEWHERE, owed: true);

        $this->signIn($this->memberOf(self::HERE, self::ELSEWHERE), $request);

        $this->assertSame(self::ELSEWHERE, $this->opened()->organizationId());
        $this->assertTrue($this->opened()->isChoiceOwed());
    }

    /** The link was opened on a computer where somebody else is signed in, to an organization both belong to. */
    public function testWhereAnotherPersonWorksSaysNothingAboutThisOne(): void
    {
        $request = $this->admittedIn(self::ELSEWHERE, self::SOMEBODY_ELSE);

        $this->signIn($this->memberOf(self::HERE, self::ELSEWHERE), $request);

        $this->assertSame(self::HERE, $this->opened()->organizationId());
        $this->assertTrue($this->opened()->isChoiceOwed());
    }

    public function testTheChoiceAnotherPersonOwesIsNotInherited(): void
    {
        $request = $this->admittedIn(self::ELSEWHERE, self::SOMEBODY_ELSE, owed: true);

        $this->signIn($this->memberOf(self::HERE), $request);

        $this->assertFalse($this->opened()->isChoiceOwed());
    }

    /**
     * The page goes on with the tag it is told, unless the new session is of another organization than the page shows.
     */
    #[DataProvider('provideTheTagIsAnnouncedOnlyToAPageOfTheSameOrganizationCases')]
    public function testTheTagIsAnnouncedOnlyToAPageOfTheSameOrganization(?string $left, bool $announced): void
    {
        $request = null === $left ? $this->request() : $this->admittedIn($left);

        $this->signIn($this->memberOf(self::HERE), $request);

        $response = new Response();
        (new SessionTagHeader())->onResponse(new ResponseEvent(
            $this->createStub(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            $response,
        ));
        $this->assertSame(
            $announced ? SessionTag::of(SessionId::fromString((string) $this->opened()->getId())) : null,
            $response->headers->get(SessionTagHeader::NAME),
        );
    }

    /**
     * @return iterable<string, array{?string, bool}>
     */
    public static function provideTheTagIsAnnouncedOnlyToAPageOfTheSameOrganizationCases(): iterable
    {
        yield 'a sign-in' => [null, true];
        yield 'a renewal' => [\strtoupper(self::HERE), true];
        yield 'a renewal of somebody who may no longer work there' => [self::ELSEWHERE, false];
    }

    public function testAMembershipStoreOutageIsTheGates503(): void
    {
        $outage = $this->createStub(DbalException::class);
        $memberships = $this->createStub(PersonMemberships::class);
        $memberships->method('of')->willThrowException($outage);

        $thrown = $this->failingLogin($memberships);

        $this->assertInstanceOf(SessionStoreUnavailable::class, $thrown);
        $this->assertSame('service-unavailable', $thrown->type());
        $this->assertSame($outage, $thrown->getPrevious());
        $this->assertFailedClosed();
    }

    /**
     * Permanent rather than transient: a 503 would invite a retry that meets the same gap and send the
     * operator to a store that is up.
     */
    public function testAnIdentityWithNoMembershipIsUnresolvableRatherThanAnOutage(): void
    {
        $memberships = $this->createStub(PersonMemberships::class);
        $memberships->method('of')->willReturn([]);

        $thrown = $this->failingLogin($memberships);

        $this->assertInstanceOf(SessionAdmissionUnresolvable::class, $thrown);
        $this->assertSame('session-admission-unresolvable', $thrown->type());
        $this->assertSame([], $thrown->context(), 'the identity is a person, so no id travels');
        $this->assertFailedClosed();
    }

    /** The session store's own 503 is already the right answer, so it is not wrapped a second time. */
    public function testTheSessionStoresOwnUnavailabilityPropagatesAsRaised(): void
    {
        $outage = SessionStoreUnavailable::storeUnreachable();
        $store = $this->createStub(SessionRepository::class);
        $store->method('save')->willThrowException($outage);

        $this->assertSame($outage, $this->failingLogin($this->memberOfAnOrganization(), $store));
        $this->assertFailedClosed();
    }

    /**
     * An identity walled while the login was in flight is refused by the mint itself, under the identity's row
     * lock, and answered with the wall the firewall shows when the write lands first; an erased one keeps the
     * mint's uniform 401, indistinguishable from a wrong password.
     *
     * @param class-string<Throwable> $answer
     */
    #[DataProvider('provideAnIdentityNoLongerAdmissibleAtTheMintMeetsItsWallCases')]
    public function testAnIdentityNoLongerAdmissibleAtTheMintMeetsItsWall(
        SubjectAdmission $reason,
        string $answer,
    ): void {
        $this->subjectLock->admission = $reason;

        $thrown = $this->failingLogin($this->memberOfAnOrganization());

        $this->assertInstanceOf($answer, $thrown);
        $this->assertFailedClosed();
    }

    /**
     * @return iterable<string, array{SubjectAdmission, class-string<Throwable>}>
     */
    public static function provideAnIdentityNoLongerAdmissibleAtTheMintMeetsItsWallCases(): iterable
    {
        yield 'suspended → 403 account-suspended' => [SubjectAdmission::Suspended, AccountSuspended::class];
        yield 'deactivated → 403 account-deactivated' => [SubjectAdmission::Deactivated, AccountDeactivated::class];
        yield 'gone → the uniform 401' => [SubjectAdmission::Gone, SessionSubjectNotAdmissible::class];
    }

    #[DataProvider('provideAnUnexpectedFailurePropagatesUntouchedCases')]
    public function testAnUnexpectedFailurePropagatesUntouched(Throwable $failure): void
    {
        $memberships = $this->createStub(PersonMemberships::class);
        $memberships->method('of')->willThrowException($failure);

        $this->assertSame($failure, $this->failingLogin($memberships));
        $this->assertFailedClosed();
    }

    /**
     * @return iterable<string, array{Throwable}>
     */
    public static function provideAnUnexpectedFailurePropagatesUntouchedCases(): iterable
    {
        yield 'a programming error' => [new LogicException('a bug in the minting')];
    }

    /**
     * A factor enabled after the gate decided "not required" is caught at mint time: no session, the uniform refusal.
     */
    public function testAFactorEnabledSinceTheGateDecidedRefusesTheMint(): void
    {
        $this->factors = new InMemoryTotpFactorRepository(TotpFactorMother::enabledFor());

        $this->expectException(SecondStepRefused::class);

        try {
            $this->listener($this->memberOfAnOrganization())(
                $this->loginSuccess(SecondStep::notRequired(UserMother::DEFAULT_ID)),
            );
        } finally {
            $this->assertFailedClosed();
        }
    }

    public function testALoginWithoutAnyStatementIsRefusedWhenAFactorIsEnabled(): void
    {
        $this->factors = new InMemoryTotpFactorRepository(TotpFactorMother::enabledFor());

        $this->expectException(SecondStepRefused::class);

        try {
            $this->listener($this->memberOfAnOrganization())($this->loginSuccess());
        } finally {
            $this->assertFailedClosed();
        }
    }

    public function testAnAcceptedCodeMintsDespiteTheEnabledFactor(): void
    {
        $this->factors = new InMemoryTotpFactorRepository(TotpFactorMother::enabledFor());

        $this->listener($this->memberOfAnOrganization())(
            $this->loginSuccess(SecondStep::accepted(UserMother::DEFAULT_ID)),
        );

        $this->assertCount(1, $this->sessions->saved);
    }

    public function testAStatementAboutAnotherIdentityDoesNotCount(): void
    {
        $this->factors = new InMemoryTotpFactorRepository(TotpFactorMother::enabledFor());

        $this->expectException(SecondStepRefused::class);

        $this->listener($this->memberOfAnOrganization())(
            $this->loginSuccess(SecondStep::accepted('0190f500-0000-7000-8000-0000000000ff')),
        );
    }

    private function signIn(PersonMemberships $memberships, ?Request $request = null): Request
    {
        $request ??= $this->request();
        $this->listener($memberships)($this->loginSuccess(request: $request));

        return $request;
    }

    private function request(): Request
    {
        $request = new Request();
        $request->setSession($this->nativeSession);

        return $request;
    }

    private function admittedIn(
        string $organizationId,
        string $userId = UserMother::DEFAULT_ID,
        ?bool $owed = null,
    ): Request {
        $session = SessionMother::active(userId: $userId, organizationId: $organizationId);

        if (true === $owed) {
            $session->oweChoice();
        }

        $request = $this->request();
        $request->attributes->set(SessionAdmissionGate::ADMITTED_SESSION_ATTRIBUTE, $session);

        return $request;
    }

    private function failingLogin(PersonMemberships $memberships, ?SessionRepository $store = null): Throwable
    {
        try {
            $this->listener($memberships, $store)($this->loginSuccess());
        } catch (Throwable $throwable) {
            return $throwable;
        }

        $this->fail('Expected the minting to fail.');
    }

    private function assertFailedClosed(): void
    {
        $this->assertFalse(
            $this->nativeSession->has(self::TOKEN_KEY),
            'a failed minting must not answer with a session the firewall would replay as an admitted identity',
        );
        $this->assertSame([], $this->sessions->saved, 'no registry row may exist for a login that failed');
    }

    private function memberOfAnOrganization(): PersonMemberships
    {
        return $this->memberOf(Uuid::generate());
    }

    private function memberOf(string ...$organizationIds): HeldMemberships
    {
        return new HeldMemberships(...\array_map(
            static fn (string $id): HeldMembership => HeldMembershipMother::activeIn($id),
            \array_values($organizationIds),
        ));
    }

    private function listener(
        PersonMemberships $memberships,
        ?SessionRepository $store = null,
    ): SessionMintingSuccessListener {
        return new SessionMintingSuccessListener(
            new StartSession(
                $store ?? $this->sessions,
                new RecordingCurrentSessionReference(),
                new RecordingEventBus(),
                new InlineTransactionManager(),
                new FixedClock(SystemClock::now()),
                $this->subjectLock,
            ),
            new ChooseSignInOrganization($memberships, new OrganizationsLastOpened($this->sessions)),
            $this->factors,
        );
    }

    private function loginSuccess(?SecondStep $statement = null, ?Request $request = null): LoginSuccessEvent
    {
        $request ??= $this->request();

        $passport = new SelfValidatingPassport(new UserBadge(UserMother::DEFAULT_EMAIL));

        if ($statement instanceof SecondStep) {
            $passport->setAttribute(SecondStepLoginGate::PROOF_ATTRIBUTE, $statement);
        }

        $event = $this->createStub(LoginSuccessEvent::class);
        $event->method('getUser')->willReturn(new SecurityUser(UserMother::create()));
        $event->method('getRequest')->willReturn($request);
        $event->method('getPassport')->willReturn($passport);

        return $event;
    }

    private function opened(): LiveSession
    {
        return $this->sessions->saved[0] ?? $this->fail('No session was opened.');
    }
}
