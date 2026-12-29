<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Infrastructure\Controller\SwitchOrganizationController;
use Erpify\Iam\Identity\Infrastructure\Http\ActiveSessionViewFactory;
use Erpify\Iam\Identity\Infrastructure\Security\SessionMintingSuccessListener;
use Erpify\Iam\Identity\Infrastructure\Security\SessionTagHeader;
use Erpify\Iam\Identity\Infrastructure\Security\StalePageGuard;
use Erpify\Iam\Session\Infrastructure\Persistence\Doctrine\DbalOrganizationSessions;
use Erpify\Organization\Membership\Infrastructure\Persistence\Doctrine\DbalPersonMemberships;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Functional\SeedsAnOrganizationMember;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie as BrowserCookie;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;

/**
 * One person of two organizations, an administrator of the first and a viewer of the second, over the real sign-in.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 * @SuppressWarnings("PHPMD.ExcessiveClassLength") the same person and browser in every case
 * @SuppressWarnings("PHPMD.TooManyMethods")
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") one test for each thing a switch may not do
 */
#[CoversClass(SwitchOrganizationController::class)]
#[CoversClass(ActiveSessionViewFactory::class)]
#[CoversClass(StalePageGuard::class)]
#[CoversClass(SessionTagHeader::class)]
#[CoversClass(SessionMintingSuccessListener::class)]
#[CoversClass(DbalPersonMemberships::class)]
#[CoversClass(DbalOrganizationSessions::class)]
final class SwitchOrganizationFunctionalTest extends WebTestCase
{
    use ResolvesContainerServices;
    use SeatsAnOrganization;
    use SeedsAnOrganizationMember;

    private const string PASSWORD = 'the-password-of-somebody-with-two-employers';

    private const string FIRST = FixedTenantContext::ORGANIZATION_ID;

    private const string SECOND = FixedTenantContext::OTHER_ORGANIZATION_ID;

    private const string OF_ADMINISTRATORS = '/api/v1/backoffice/users';

    private const string OF_ANYBODY = '/api/v1/sessions';

    private const string SIGN_OUT = '/api/v1/sessions/revoke-current';

    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJ'
        . 'AAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    private KernelBrowser $client;

    private Connection $connection;

    private string $userId;

    #[Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->connection = $this->service(EntityManagerInterface::class)->getConnection();
        $this->empty();

        $this->userId = Uuid::generate();
        $this->seatOrganization(self::FIRST);
        $this->seedAnOrganizationMember($this->userId, $this->email(), self::PASSWORD, Role::ADMIN);
        $this->seatMember($this->userId, self::SECOND, [Role::VIEWER->value]);
    }

    protected function tearDown(): void
    {
        $this->empty();
        parent::tearDown();
    }

    #[Test]
    public function theFirstSignInOpensTheOldestAndAsksUntilTheyAnswerAndThenItGoesWhereTheyWentLast(): void
    {
        $this->signIn();
        $this->client->getCookieJar()->clear();
        $this->signIn();
        $asked = $this->me();
        $this->assertTrue($asked['chooseOrganization']);
        $this->assertSame([self::FIRST, self::FIRST], $this->organizationsOf('ACTIVE'));
        $this->assertSame([true, false], \array_column($asked['memberships'], 'active'));

        $this->switchTo($this->membership($asked, 1), $asked['sessionTag']);
        self::assertResponseStatusCodeSame(204);
        $this->assertFalse($this->me()['chooseOrganization']);

        $this->client->getCookieJar()->clear();
        $this->signIn();
        $again = $this->me();
        $this->assertFalse($again['chooseOrganization']);
        $this->assertSame([false, true], \array_column($again['memberships'], 'active'));
    }

    /**
     * The browser sent it before the answer that replaced its cookie reached it, and may receive this one last: with a
     * session cookie in it, a deletion included, the good one would be lost.
     */
    #[TestWith([true])]
    #[TestWith([false])]
    #[Test]
    public function aRequestUnderTheCookieLeftBehindSaysNothingOfTheSessionCookie(bool $bySwitching): void
    {
        $this->signIn();
        $before = $this->me();
        $jar = $this->client->getCookieJar();
        $name = $this->client->getSession()?->getName() ?? '';
        $left = $jar->get($name);
        $this->assertInstanceOf(BrowserCookie::class, $left);

        [$path, $payload] = $this->aChange($before, $bySwitching);
        $this->send(Request::METHOD_POST, $path, $before['sessionTag'], $payload);
        self::assertResponseStatusCodeSame(204);
        $good = $jar->get($name);
        $this->assertInstanceOf(BrowserCookie::class, $good);

        // Refused in one and served in the other, a route that asks for nobody.
        foreach ([self::OF_ANYBODY => 401, '/api/v1/health' => 200] as $late => $status) {
            $jar->set($left);
            $this->send(Request::METHOD_GET, $late, $before['sessionTag']);

            self::assertResponseStatusCodeSame($status);
            $this->assertNotContains($name, \array_map(
                static fn (Cookie $cookie): string => $cookie->getName(),
                $this->client->getResponse()->headers->getCookies(),
            ), $late);
        }

        $jar->set($good);
        $this->assertSame([$bySwitching ? 'VIEWER' : 'ADMIN'], $this->me()['roles']);
    }

    /**
     * Somebody presses "sign out" while a change is on its way. Answered after it, signing out does not know the cookie
     * it came with, says so and touches none: asked again with the one the browser holds then, it ends that one.
     * Answered before it, the change finds no session and opens none.
     */
    #[TestWith([true, true])]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    #[TestWith([false, false])]
    #[Test]
    public function signingOutBesideAChangeEndsSignedOutInEitherOrder(bool $changeFirst, bool $bySwitching): void
    {
        $this->signIn();
        $me = $this->me();
        $jar = $this->client->getCookieJar();
        $left = $jar->get($this->client->getSession()?->getName() ?? '');
        $this->assertInstanceOf(BrowserCookie::class, $left);

        [$path, $payload] = $this->aChange($me, $bySwitching);

        if ($changeFirst) {
            $this->send(Request::METHOD_POST, $path, $me['sessionTag'], $payload);
            self::assertResponseStatusCodeSame(204);
            $good = $jar->get($left->getName());
            $this->assertInstanceOf(BrowserCookie::class, $good);
            $jar->set($left);
            $this->send(Request::METHOD_POST, self::SIGN_OUT);
            self::assertResponseStatusCodeSame(401);
            $jar->set($good);
        }

        $this->send(Request::METHOD_POST, self::SIGN_OUT);
        self::assertResponseStatusCodeSame(204);

        if (!$changeFirst) {
            $jar->set($left);
            $this->send(Request::METHOD_POST, $path, $me['sessionTag'], $payload);
            self::assertResponseStatusCodeSame(401);
        }

        $this->send(Request::METHOD_GET, '/api/v1/me');
        self::assertResponseStatusCodeSame(401);
        $this->assertSame([], $this->organizationsOf('ACTIVE'));
    }

    #[Test]
    public function ofTwoTabsThatChangeOrganizationTheLastOneWins(): void
    {
        $this->signIn();
        $tab = $this->me();
        $this->switchTo($this->membership($tab, 1), $tab['sessionTag']);
        self::assertResponseStatusCodeSame(204);

        $this->switchTo($this->membership($tab, 0), $tab['sessionTag']);

        self::assertResponseStatusCodeSame(204);
        $this->assertSame([self::FIRST], $this->organizationsOf('ACTIVE'));
        $this->assertSame([true, false], \array_column($this->me()['memberships'], 'active'));
    }

    #[Test]
    public function aSwitchChangesWhatThePersonMayDoAndEndsTheSessionItLeaves(): void
    {
        $this->signIn();
        $before = $this->me();
        $cookie = $this->sessionCookie();
        $this->send(Request::METHOD_GET, self::OF_ADMINISTRATORS, $before['sessionTag']);
        self::assertResponseIsSuccessful();

        Clock::set(new MockClock(SystemClock::now()->modify('+1 day')));
        $this->switchTo($this->membership($before, 1), $before['sessionTag']);

        self::assertResponseStatusCodeSame(204);
        $realtime = $this->client->getResponse()->headers->getCookies();
        $realtime = \array_find($realtime, static fn (Cookie $one): bool => 'mercureAuthorization' === $one->getName());
        $this->assertTrue($realtime?->isCleared(), 'it goes on hearing the organization it left');
        $this->assertTrue($this->client->getResponse()->headers->has('Set-Cookie'));
        $this->assertFalse($this->client->getResponse()->headers->has(SessionTagHeader::NAME));
        $this->assertNotSame($cookie, $this->sessionCookie(), 'the old cookie opens nothing any more');
        $after = $this->me();
        $this->assertSame(['VIEWER'], $after['roles']);
        $this->assertNotSame($before['sessionTag'], $after['sessionTag']);
        $this->send(Request::METHOD_GET, self::OF_ADMINISTRATORS, $after['sessionTag']);
        self::assertResponseStatusCodeSame(403);
        $this->assertSame([self::FIRST], $this->organizationsOf('REVOKED'));
        $this->assertSame([self::SECOND], $this->organizationsOf('ACTIVE'));
        $this->assertCount(1, $this->rows('SELECT DISTINCT expires_at FROM iam_session'), 'it prolonged the sign-in');
    }

    #[Test]
    public function confirmingWhereTheyAreAnswersTheQuestionAndOpensNothing(): void
    {
        $this->signIn();
        $asked = $this->me();

        $this->switchTo($this->membership($asked, 0), $asked['sessionTag']);

        self::assertResponseStatusCodeSame(204);
        $now = $this->me();
        $this->assertFalse($now['chooseOrganization']);
        $this->assertSame($asked['sessionTag'], $now['sessionTag']);
        $this->assertCount(1, $this->rows('SELECT id FROM iam_session'));

        $this->client->getCookieJar()->clear();
        $this->signIn();
        $this->assertFalse($this->me()['chooseOrganization'], 'where they are is where they said they work');
    }

    #[Test]
    public function aPasswordChangeCarriesTheQuestionIntoTheSessionItOpens(): void
    {
        $this->signIn();

        $this->send(Request::METHOD_POST, '/api/v1/me/password', $this->me()['sessionTag'], [
            'currentPassword' => self::PASSWORD,
            'newPassword' => 'an' . self::PASSWORD,
        ]);

        self::assertResponseStatusCodeSame(204);
        $this->assertTrue($this->me()['chooseOrganization']);
    }

    /**
     * The same answer for a membership that is suspended, for one that is somebody else's and for none.
     */
    #[Test]
    public function aMembershipTheyMayNotWorkUnderIsNotFoundWhateverItIs(): void
    {
        $colleague = Uuid::generate();
        $this->seatMember($colleague, self::SECOND, [Role::ADMIN->value]);
        $this->signIn();
        $me = $this->me();
        $this->owner()->executeStatement(
            "UPDATE membership SET status = 'SUSPENDED' WHERE id = CAST(? AS uuid)",
            [$this->membership($me, 1)],
        );
        $theirs = $this->owner()->fetchOne('SELECT id FROM membership WHERE user_id = CAST(? AS uuid)', [$colleague]);
        $answers = [];

        foreach ([$this->membership($me, 1), $theirs, Uuid::generate(), self::SECOND] as $membershipId) {
            $this->assertIsString($membershipId);
            $this->switchTo($membershipId, $me['sessionTag']);
            self::assertResponseStatusCodeSame(404);
            $answer = $this->answer();
            unset($answer['instance'], $answer['correlation-id'], $answer['debug']);
            $answers[] = \json_encode($answer, JSON_THROW_ON_ERROR);
        }

        $this->assertCount(1, \array_unique($answers));
        $this->assertStringContainsString('membership-not-found', $answers[0]);
        $this->assertSame([self::FIRST], $this->organizationsOf('ACTIVE'));
        $this->assertCount(1, $this->me()['memberships'], 'a suspended one is not offered');
    }

    #[Test]
    #[DataProvider('provideAPageOfTheOrganizationLeftBehindReadsAndWritesNothingCases')]
    public function aPageOfTheOrganizationLeftBehindReadsAndWritesNothing(string $method, string $path): void
    {
        $this->signIn();
        $page = $this->me();
        $this->switchTo($this->membership($page, 1), $page['sessionTag']);

        $this->send($method, $path, $page['sessionTag'], ['name' => 'Written elsewhere']);

        self::assertResponseStatusCodeSame(409);
        $this->assertSame('active-membership-changed', $this->answer()['type'] ?? null);
        $this->assertSame([], $this->rows('SELECT id FROM bank'));
        $this->assertSame([self::SECOND], $this->organizationsOf('ACTIVE'), 'being refused ends no session');
    }

    /** @return iterable<string, array{string, string}> */
    public static function provideAPageOfTheOrganizationLeftBehindReadsAndWritesNothingCases(): iterable
    {
        yield 'a list' => [Request::METHOD_GET, self::OF_ANYBODY];
        yield 'a write' => [Request::METHOD_POST, '/api/v1/backoffice/banks'];
    }

    #[Test]
    public function aPageOfAnotherSessionStillSignsOut(): void
    {
        $this->signIn();
        $page = $this->me();
        $this->switchTo($this->membership($page, 1), $page['sessionTag']);

        $this->send(Request::METHOD_POST, '/api/v1/sessions/revoke-current', $page['sessionTag']);

        self::assertResponseIsSuccessful();
        $this->assertSame([], $this->organizationsOf('ACTIVE'));
    }

    /** The account is one, so its picture is too, and each organization shows it. */
    #[Test]
    public function theirPictureIsTheSameInBoth(): void
    {
        $this->signIn();
        $me = $this->me();
        $avatar = \sprintf('/api/v1/backoffice/users/%s/avatar', $this->userId);
        $png = \base64_decode(self::PNG, true);
        $this->client->request(Request::METHOD_PUT, $avatar, server: [
            'CONTENT_TYPE' => 'image/png',
            'CONTENT_LENGTH' => (string) \strlen($png),
            'HTTP_ORIGIN' => 'http://localhost',
            'HTTP_X_SESSION_TAG' => $me['sessionTag'],
        ], content: $png);
        self::assertResponseIsSuccessful();
        $this->send(Request::METHOD_GET, $avatar);
        self::assertResponseIsSuccessful();
        $here = $this->client->getInternalResponse()->getContent();

        $this->switchTo($this->membership($me, 1), $me['sessionTag']);
        $this->send(Request::METHOD_GET, $avatar);

        self::assertResponseIsSuccessful();
        $this->assertNotSame('', $here);
        $this->assertSame($here, $this->client->getInternalResponse()->getContent());
    }

    /** Whoever may work in one organization alone has no other to write into. */
    #[Test]
    public function aWriteThatSaysNothingIsRefusedToSomebodyOfSeveralOrganizationsOnly(): void
    {
        $this->signIn();
        $this->send(Request::METHOD_POST, '/api/v1/sessions/revoke-others');
        self::assertResponseStatusCodeSame(409);
        $this->send(Request::METHOD_GET, self::OF_ANYBODY);
        self::assertResponseIsSuccessful();

        $this->owner()->executeStatement(
            "UPDATE membership SET status = 'SUSPENDED' WHERE organization_id = CAST(? AS uuid)",
            [self::SECOND],
        );
        $this->send(Request::METHOD_POST, '/api/v1/sessions/revoke-others');
        self::assertResponseIsSuccessful();
    }

    #[Test]
    public function anOrganizationIsNeverNamedInPlaceOfAMembership(): void
    {
        $this->signIn();
        $tag = $this->me()['sessionTag'];

        foreach ([['organizationId' => self::SECOND], ['membershipId' => 'the second one']] as $payload) {
            $this->send(Request::METHOD_POST, '/api/v1/sessions/switch-organization', $tag, $payload);
            self::assertResponseStatusCodeSame(422);
        }

        $this->assertSame([self::FIRST], $this->organizationsOf('ACTIVE'));
    }

    private function signIn(): void
    {
        $this->send(
            Request::METHOD_POST,
            '/api/v1/backoffice/login',
            payload: ['email' => $this->email(), 'password' => self::PASSWORD],
        );
        self::assertResponseStatusCodeSame(204);
        $this->assertTrue($this->client->getResponse()->headers->has(SessionTagHeader::NAME));
    }

    /**
     * @param array{memberships: array<int, array{id: string}>, ...} $me
     *
     * @return array{string, array<string, string>}
     */
    private function aChange(array $me, bool $bySwitching): array
    {
        return $bySwitching
            ? ['/api/v1/sessions/switch-organization', ['membershipId' => $this->membership($me, 1)]]
            : ['/api/v1/me/password', ['currentPassword' => self::PASSWORD, 'newPassword' => 'an' . self::PASSWORD]];
    }

    private function switchTo(string $membershipId, string $tag): void
    {
        $payload = ['membershipId' => $membershipId];
        $this->send(Request::METHOD_POST, '/api/v1/sessions/switch-organization', $tag, $payload);
    }

    /**
     * @return array{
     *     memberships: array<int, array{id: string, organizationName: string, active: bool}>,
     *     chooseOrganization: bool,
     *     sessionTag: string,
     *     roles: list<string>
     * }
     */
    private function me(): array
    {
        $this->send(Request::METHOD_GET, '/api/v1/me');
        self::assertResponseIsSuccessful();

        /**
         * @var array{data: array{
         *     memberships: array<int, array{id: string, organizationName: string, active: bool}>,
         *     chooseOrganization: bool,
         *     sessionTag: string,
         *     roles: list<string>
         * }} $answer
         */
        $answer = $this->answer();

        return $answer['data'];
    }

    /**
     * @param array{memberships: array<int, array{id: string}>, ...} $me
     */
    private function membership(array $me, int $position): string
    {
        return $me['memberships'][$position]['id'] ?? $this->fail('There is no such membership.');
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function send(string $method, string $path, ?string $tag = null, array $payload = []): void
    {
        $this->client->request($method, $path, server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_ORIGIN' => 'http://localhost',
            ...null === $tag ? [] : ['HTTP_X_SESSION_TAG' => $tag],
        ], content: [] === $payload ? null : \json_encode($payload, JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>
     */
    private function answer(): array
    {
        /** @var array<string, mixed> */
        return \json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function sessionCookie(): ?string
    {
        return $this->client->getCookieJar()->get($this->client->getSession()?->getName() ?? '')?->getValue();
    }

    /**
     * @return list<mixed>
     */
    private function organizationsOf(string $status): array
    {
        return $this->rows('SELECT organization_id FROM iam_session WHERE status = ? ORDER BY created_at', [$status]);
    }

    /**
     * @param list<string> $parameters
     *
     * @return list<mixed>
     */
    private function rows(string $statement, array $parameters = []): array
    {
        return $this->owner()->fetchFirstColumn($statement, $parameters);
    }

    private function owner(): Connection
    {
        return OwnerConnection::beside($this->connection);
    }

    private function email(): string
    {
        return $this->userId . '@erpify.test';
    }

    private function empty(): void
    {
        $this->owner()->executeStatement(
            'TRUNCATE bank, iam_invitation, iam_session, membership, organization, identity_user, event_store, '
            . 'audit_log CASCADE',
        );
    }
}
