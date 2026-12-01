<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Infrastructure\Security;

use DateTimeImmutable;
use Erpify\Iam\Identity\Application\SecondStep;
use Erpify\Iam\Identity\Application\TotpSecretVault;
use Erpify\Iam\Identity\Domain\Entity\TotpFactor;
use Erpify\Iam\Identity\Domain\Exception\SecondFactorRequired;
use Erpify\Iam\Identity\Domain\Exception\SecondStepRefused;
use Erpify\Iam\Identity\Infrastructure\Security\ClearLockoutOnLoginSuccess;
use Erpify\Iam\Identity\Infrastructure\Security\Rfc6238TotpAlgorithm;
use Erpify\Iam\Identity\Infrastructure\Security\SecondStepLoginGate;
use Erpify\Iam\Identity\Infrastructure\Security\SecurityUser;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Unit\Iam\Identity\Application\InMemoryTotpFactorRepository;
use Erpify\Tests\Unit\Iam\Identity\Application\SecondStepDoubles;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\TotpFactorMother;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionAttribute;
use ReflectionClass;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\UserProviderInterface;
use Symfony\Component\Security\Http\Authenticator\Debug\TraceableAuthenticator;
use Symfony\Component\Security\Http\Authenticator\JsonLoginAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Component\Security\Http\HttpUtils;
use Throwable;

/**
 * The gate's branches, decided by how the login was authenticated: a statement naming the identity passes, a
 * password sign-in evaluates the body's code, anything else fails closed — and every withheld login leaves no token
 * in storage and an invalidated session. The prover and its verifier are the real ones over in-memory rows.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the firewall's event, passport, token and session the gate reads
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") one test per branch of the gate
 * @SuppressWarnings("PHPMD.TooManyMethods") those tests and the event builders they share
 */
#[CoversClass(SecondStepLoginGate::class)]
final class SecondStepLoginGateTest extends TestCase
{
    private const string NOW = '2041-03-07T10:15:20+00:00';

    private const string SECRET = 'twenty-bytes-secret!';

    private TokenStorage $tokens;

    private TotpSecretVault $vault;

    protected function setUp(): void
    {
        parent::setUp();
        SystemClock::set(FixedClock::at(self::NOW));
        $this->tokens = new TokenStorage();
        $this->vault = SecondStepDoubles::vault();
    }

    #[Test]
    public function aPasswordSignInWithoutAFactorPassesAndKeepsItsToken(): void
    {
        $event = $this->passwordSignIn(['email' => UserMother::DEFAULT_EMAIL, 'password' => 'x', 'code' => '1']);

        $this->gate()($event);

        $this->assertInstanceOf(TokenInterface::class, $this->tokens->getToken());
    }

    #[Test]
    public function aPasswordSignInWithAnEnabledFactorAndNoCodeIsWithheldAsSecondFactorRequired(): void
    {
        $event = $this->passwordSignIn(['email' => UserMother::DEFAULT_EMAIL, 'password' => 'x']);

        $this->assertWithheld($event, SecondFactorRequired::class, $this->enabledFactor());
    }

    #[Test]
    public function aPasswordSignInWithARefusedCodeIsWithheldWithTheUniformRefusal(): void
    {
        $factor = $this->enabledFactor();
        $event = $this->passwordSignIn(['email' => UserMother::DEFAULT_EMAIL, 'password' => 'x', 'code' => '12ab']);

        $this->assertWithheld($event, SecondStepRefused::class, $factor);
        $this->assertSame(1, $factor->failedCodeAttempts(), 'the refusal is counted on the factor');
    }

    #[Test]
    public function aPasswordSignInWithAnAcceptedCodePasses(): void
    {
        $factor = $this->enabledFactor();
        $event = $this->passwordSignIn([
            'email' => UserMother::DEFAULT_EMAIL,
            'password' => 'x',
            'code' => (new Rfc6238TotpAlgorithm())->codeAt(self::SECRET, $this->step()),
        ]);

        $this->gate($factor)($event);

        $this->assertInstanceOf(TokenInterface::class, $this->tokens->getToken());
        $this->assertSame($this->step(), $factor->lastAcceptedStep());
    }

    #[Test]
    public function anAcceptedCodeIsRecordedOnThePassportForTheMintToReCheck(): void
    {
        $factor = $this->enabledFactor();
        $event = $this->passwordSignIn([
            'email' => UserMother::DEFAULT_EMAIL,
            'password' => 'x',
            'code' => (new Rfc6238TotpAlgorithm())->codeAt(self::SECRET, $this->step()),
        ]);

        $this->gate($factor)($event);

        $statement = $event->getPassport()->getAttribute(SecondStepLoginGate::PROOF_ATTRIBUTE);
        $this->assertInstanceOf(SecondStep::class, $statement);
        $this->assertTrue($statement->codeAccepted);
        $this->assertTrue($statement->concerns(UserMother::DEFAULT_ID));
    }

    #[Test]
    public function aPasswordSignInWithoutAFactorRecordsThatNoStepWasRequired(): void
    {
        $event = $this->passwordSignIn(['email' => UserMother::DEFAULT_EMAIL, 'password' => 'x']);

        $this->gate()($event);

        $statement = $event->getPassport()->getAttribute(SecondStepLoginGate::PROOF_ATTRIBUTE);
        $this->assertInstanceOf(SecondStep::class, $statement);
        $this->assertFalse($statement->codeAccepted);
    }

    /**
     * A code that is not a string is evaluated as one fixed value the algorithm can never match, so it is refused
     * and counted like a wrong code, whatever its JSON shape.
     */
    #[Test]
    #[DataProvider('provideACodeThatIsNotAStringIsRefusedAndCountedCases')]
    public function aCodeThatIsNotAStringIsRefusedAndCounted(mixed $code): void
    {
        $factor = $this->enabledFactor();
        $event = $this->passwordSignIn(['email' => UserMother::DEFAULT_EMAIL, 'password' => 'x', 'code' => $code]);

        $this->assertWithheld($event, SecondStepRefused::class, $factor);
        $this->assertSame(1, $factor->failedCodeAttempts());
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function provideACodeThatIsNotAStringIsRefusedAndCountedCases(): iterable
    {
        yield 'a number' => [123456];
        yield 'a list' => [['1', '2']];
        yield 'an object' => [['code' => '123456']];
        yield 'a boolean' => [true];
    }

    #[Test]
    public function aCodeLongerThanAnyCodeIsRefusedWithoutBeingCounted(): void
    {
        $factor = $this->enabledFactor();
        $event = $this->passwordSignIn([
            'email' => UserMother::DEFAULT_EMAIL,
            'password' => 'x',
            'code' => \str_repeat('1', 33),
        ]);

        $this->assertWithheld($event, SecondStepRefused::class, $factor);
        $this->assertSame(0, $factor->failedCodeAttempts(), 'an over-length value is not a guess at a code');
    }

    #[Test]
    public function aBodyThatIsNotJsonCarriesNoCode(): void
    {
        $event = $this->event($this->passwordPassport(), new SecurityUser(UserMother::create()), 'not json');

        $this->assertWithheld($event, SecondFactorRequired::class, $this->enabledFactor());
    }

    /**
     * Under the profiler the firewall hands the event a traceable wrapper; the gate looks through it, so a password
     * sign-in is still recognised as one rather than failing closed as an unknown authenticator.
     */
    #[Test]
    public function aTracedPasswordSignInIsStillAPasswordSignIn(): void
    {
        $user = new SecurityUser(UserMother::create());
        $token = new PostAuthenticationToken($user, 'main', $user->getRoles());
        $this->tokens->setToken($token);
        $request = Request::create('/api/v1/backoffice/login', Request::METHOD_POST, content: '{}');
        $request->setSession(new Session(new MockArraySessionStorage()));

        $event = new LoginSuccessEvent(
            new TraceableAuthenticator(
                new JsonLoginAuthenticator(new HttpUtils(), $this->createStub(UserProviderInterface::class)),
            ),
            $this->passwordPassport(),
            $token,
            $request,
            null,
            'main',
        );

        $this->assertWithheld($event, SecondFactorRequired::class, $this->enabledFactor());
    }

    #[Test]
    public function aLoginWithoutAnIdentityItCanNameFailsClosed(): void
    {
        $user = new InMemoryUser('someone', null);
        $token = new PostAuthenticationToken($user, 'main', []);
        $this->tokens->setToken($token);
        $request = Request::create('/api/v1/backoffice/login', Request::METHOD_POST, content: '{}');
        $request->setSession(new Session(new MockArraySessionStorage()));

        $event = new LoginSuccessEvent(
            new JsonLoginAuthenticator(new HttpUtils(), $this->createStub(UserProviderInterface::class)),
            new SelfValidatingPassport(new UserBadge('someone', static fn (): InMemoryUser => $user)),
            $token,
            $request,
            null,
            'main',
        );

        $this->assertWithheld($event, LogicException::class);
    }

    #[Test]
    public function aProgrammaticLoginPassesBehindAStatementNamingItsIdentity(): void
    {
        $event = $this->programmaticLogin(SecondStep::accepted(UserMother::DEFAULT_ID));

        $this->gate($this->enabledFactor())($event);

        $this->assertInstanceOf(TokenInterface::class, $this->tokens->getToken());
    }

    #[Test]
    public function aProgrammaticLoginWithAStatementAboutAnotherIdentityFailsClosed(): void
    {
        $event = $this->programmaticLogin(SecondStep::accepted('0190f500-0000-7000-8000-0000000000ee'));

        $this->assertWithheld($event, LogicException::class);
    }

    #[Test]
    public function aProgrammaticLoginWithNoStatementFailsClosed(): void
    {
        $this->assertWithheld($this->programmaticLogin(null), LogicException::class);
    }

    /**
     * Above the framework's own listeners (priority 0: the throttle's reset, the session migration, the rehash) and
     * above every application listener that clears, rotates or mints.
     */
    #[Test]
    public function theGateRunsBeforeAnythingIsResetClearedOrMinted(): void
    {
        $gate = $this->registeredPriority(SecondStepLoginGate::class);

        $this->assertGreaterThan(0, $gate);
        $this->assertGreaterThan($this->registeredPriority(ClearLockoutOnLoginSuccess::class), $gate);
    }

    /**
     * @param class-string $listener
     */
    private function registeredPriority(string $listener): int
    {
        $priorities = \array_map(
            static fn (ReflectionAttribute $attribute): int => $attribute->newInstance()->priority ?? 0,
            (new ReflectionClass($listener))->getAttributes(AsEventListener::class),
        );
        $this->assertCount(1, $priorities, $listener . ' must be registered by exactly one attribute');

        return \array_sum($priorities);
    }

    /**
     * @param class-string<Throwable> $expected
     */
    private function assertWithheld(LoginSuccessEvent $event, string $expected, TotpFactor ...$factors): void
    {
        $session = $event->getRequest()->getSession();
        $session->set('marker', 'held before the login');

        try {
            $this->gate(...$factors)($event);
            $this->fail('The login must be withheld.');
        } catch (Throwable $throwable) {
            $this->assertInstanceOf($expected, $throwable);
        }

        $this->assertNull($this->tokens->getToken(), 'a withheld login leaves no token to serialise');
        $this->assertFalse($session->has('marker'), 'and its session is invalidated');
    }

    private function gate(TotpFactor ...$factors): SecondStepLoginGate
    {
        return new SecondStepLoginGate(
            SecondStepDoubles::proveSecondStepAtSignIn(new InMemoryTotpFactorRepository(...$factors), $this->vault),
            $this->tokens,
        );
    }

    /**
     * @param array<string, mixed> $body
     */
    private function passwordSignIn(array $body): LoginSuccessEvent
    {
        return $this->event(
            $this->passwordPassport(),
            new SecurityUser(UserMother::create()),
            (string) \json_encode($body),
        );
    }

    private function passwordPassport(): Passport
    {
        $user = new SecurityUser(UserMother::create());

        return new Passport(
            new UserBadge(UserMother::DEFAULT_EMAIL, static fn (): SecurityUser => $user),
            new PasswordCredentials('x'),
        );
    }

    private function programmaticLogin(?SecondStep $statement): LoginSuccessEvent
    {
        $user = new SecurityUser(UserMother::create());
        $passport = new SelfValidatingPassport(
            new UserBadge(UserMother::DEFAULT_EMAIL, static fn (): SecurityUser => $user),
        );

        if ($statement instanceof SecondStep) {
            $passport->setAttribute(SecondStepLoginGate::PROOF_ATTRIBUTE, $statement);
        }

        return $this->event($passport, $user, '{"code":"123456"}');
    }

    private function event(Passport $passport, SecurityUser $user, string $content): LoginSuccessEvent
    {
        $request = Request::create('/api/v1/backoffice/login', Request::METHOD_POST, content: $content);
        $request->setSession(new Session(new MockArraySessionStorage()));

        $token = new PostAuthenticationToken($user, 'main', $user->getRoles());
        $this->tokens->setToken($token);

        return new LoginSuccessEvent(
            new JsonLoginAuthenticator(new HttpUtils(), $this->createStub(UserProviderInterface::class)),
            $passport,
            $token,
            $request,
            null,
            'main',
        );
    }

    private function enabledFactor(): TotpFactor
    {
        $factor = TotpFactorMother::pendingFor(
            sealedSecret: $this->vault->seal(TotpFactorMother::DEFAULT_SCOPE_ID, UserMother::DEFAULT_ID, self::SECRET),
        );
        $factor->enable($this->step() - 5, new DateTimeImmutable(self::NOW));

        return $factor;
    }

    private function step(): int
    {
        return \intdiv((new DateTimeImmutable(self::NOW))->getTimestamp(), Rfc6238TotpAlgorithm::PERIOD_SECONDS);
    }
}
