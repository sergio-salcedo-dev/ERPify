<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Session;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Infrastructure\Security\NarrowedRealtimeCookieListener;
use Erpify\Iam\Session\Infrastructure\Controller\RevokeCurrentSessionController;
use Erpify\Iam\Session\Infrastructure\Security\RealtimeCookieListener;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\Iam\Identity\SeatsAnEnabledSecondFactor;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeedsAnOrganizationMember;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;

/**
 * The browser loses the hub's cookie each time it stops acting for whoever the cookie was issued to.
 *
 * @internal
 */
#[CoversClass(NarrowedRealtimeCookieListener::class)]
#[CoversClass(RealtimeCookieListener::class)]
#[CoversClass(RevokeCurrentSessionController::class)]
final class RealtimeCookieEndsWithTheSessionFunctionalTest extends WebTestCase
{
    use ResolvesContainerServices;
    use SeatsAnEnabledSecondFactor;
    use SeedsAnOrganizationMember;

    private const string PASSWORD = 'the-password-of-a-realtime-subscriber';

    private KernelBrowser $client;

    private Connection $connection;

    private string $userId;

    private string $email;

    #[Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->connection = $this->service(EntityManagerInterface::class)->getConnection();
        $this->userId = Uuid::generate();
        $this->email = \sprintf('realtime-%s@erpify.test', \str_replace('-', '', $this->userId));
        $this->seedAnOrganizationMember($this->userId, $this->email, self::PASSWORD);
    }

    protected function tearDown(): void
    {
        $id = ['id' => $this->userId];
        $owner = OwnerConnection::beside($this->connection);
        $owner->executeStatement(
            'DELETE FROM event_store WHERE aggregate_id = CAST(:id AS uuid) OR aggregate_id IN'
            . ' (SELECT id FROM iam_session WHERE user_id = CAST(:id AS uuid))',
            $id,
        );
        $owner->executeStatement(
            'WITH factor AS (DELETE FROM identity_totp_factor WHERE user_id = CAST(:id AS uuid)'
            . ' RETURNING scope_id::text AS scope) DELETE FROM dek_keystore'
            . ' WHERE encryption_scope_id IN (SELECT scope FROM factor)',
            $id,
        );
        $owner->executeStatement('DELETE FROM audit_log WHERE actor_id = CAST(:id AS uuid)', $id);
        $owner->executeStatement('DELETE FROM iam_session WHERE user_id = CAST(:id AS uuid)', $id);
        $this->forgetTheOrganizationMember($this->userId, $this->email);

        parent::tearDown();
    }

    #[Test]
    public function signingInTakesAwayTheOneOfWhoeverWasThereBefore(): void
    {
        $this->signIn();

        $this->assertTakenAway();
    }

    #[Test]
    public function signingOutTakesItAway(): void
    {
        $this->signIn();
        $this->request(Request::METHOD_POST, '/api/v1/sessions/revoke-current');
        self::assertResponseIsSuccessful();

        $this->assertTakenAway();
    }

    #[Test]
    public function aSessionRevokedElsewhereTakesItAwayOnTheNextRequestAndALiveOneDoesNot(): void
    {
        $this->signIn();
        $this->request(Request::METHOD_GET, '/api/v1/sessions');
        self::assertResponseIsSuccessful();
        $this->assertNotInstanceOf(Cookie::class, $this->realtimeCookie());
        $this->request(Request::METHOD_GET, '/api/v1/no-such-route');
        self::assertResponseStatusCodeSame(404);
        $this->assertNotInstanceOf(Cookie::class, $this->realtimeCookie());

        OwnerConnection::beside($this->connection)->executeStatement(
            "UPDATE iam_session SET status = 'REVOKED' WHERE user_id = CAST(:id AS uuid)",
            ['id' => $this->userId],
        );
        $this->request(Request::METHOD_GET, '/api/v1/sessions');
        self::assertResponseStatusCodeSame(401);

        $this->assertTakenAway();
    }

    /** The registry session stays active in each: what ends is the identity it was admitted with. */
    #[Test]
    #[DataProvider('provideAnIdentityTheSessionNoLongerMatchesTakesItAwayCases')]
    public function anIdentityTheSessionNoLongerMatchesTakesItAway(string $statement): void
    {
        $this->signIn();
        $this->connection->executeStatement($statement, ['id' => $this->userId]);
        $this->request(Request::METHOD_GET, '/api/v1/sessions');
        self::assertResponseStatusCodeSame(401);

        $this->assertTakenAway();
    }

    /** @return iterable<string, array{string}> */
    public static function provideAnIdentityTheSessionNoLongerMatchesTakesItAwayCases(): iterable
    {
        $where = ' WHERE id = CAST(:id AS uuid)';

        yield 'deactivated' => ["UPDATE identity_user SET status = 'DEACTIVATED'" . $where];

        yield 'another address' => ["UPDATE identity_user SET email = 'moved-' || email" . $where];

        yield 'erased' => ['DELETE FROM identity_user' . $where];
    }

    /** Nothing later would: the identity is dropped once, and the refusals after it find nobody to drop. */
    #[Test]
    public function anIdentityDroppedUnderAPublicAnswerTakesItAway(): void
    {
        $this->signIn();
        $this->connection->executeStatement(
            "UPDATE identity_user SET status = 'DEACTIVATED' WHERE id = CAST(:id AS uuid)",
            ['id' => $this->userId],
        );
        $this->request(Request::METHOD_GET, '/api/v1/health');
        self::assertResponseIsSuccessful();
        $this->assertTakenAway();

        $this->request(Request::METHOD_GET, '/api/v1/sessions');
        self::assertResponseStatusCodeSame(401);
        $this->assertNotInstanceOf(Cookie::class, $this->realtimeCookie());
    }

    /** The account and its registry session stay as they were: what ends is the person's place in the organization. */
    #[Test]
    #[TestWith(["UPDATE membership SET status = 'SUSPENDED' WHERE user_id = CAST(:id AS uuid)"])]
    #[TestWith(['DELETE FROM membership WHERE user_id = CAST(:id AS uuid)'])]
    public function aMembershipThatNoLongerLetsThePersonWorkTakesItAway(string $statement): void
    {
        $this->signIn();
        OwnerConnection::beside($this->connection)->executeStatement($statement, ['id' => $this->userId]);
        $this->request(Request::METHOD_GET, '/api/v1/sessions');
        self::assertResponseStatusCodeSame(401);

        $this->assertTakenAway();
    }

    /** The session goes on, with fewer permissions than the cookie was given for, or with enough for all it names. */
    #[Test]
    #[TestWith(['[]', true])]
    #[TestWith(['["ADMIN"]', false])]
    public function aRoleTakenAwayTakesItAwayOnceAFeedItNamesMayNotBeRead(string $roles, bool $takenAway): void
    {
        $this->holdTheRoles('["ADMIN", "MANAGER"]');
        $this->signIn();
        $this->request(Request::METHOD_GET, '/api/v1/backoffice/banks/realtime/authorize');
        self::assertResponseIsSuccessful();
        $this->assertFalse($this->realtimeCookie()?->isCleared() ?? true);

        $this->holdTheRoles($roles);
        $this->request(Request::METHOD_GET, '/api/v1/sessions');
        self::assertResponseIsSuccessful();
        $this->assertSame($takenAway, $this->realtimeCookie()?->isCleared() ?? false);

        $this->request(Request::METHOD_GET, '/api/v1/sessions');
        $this->assertNotInstanceOf(Cookie::class, $this->realtimeCookie(), 'It is taken away once.');
    }

    #[Test]
    public function aSignInWithheldAtTheSecondStepTakesItAway(): void
    {
        $this->signIn();
        $this->seatEnabledFactor($this->userId);
        $this->request(Request::METHOD_POST, '/api/v1/backoffice/login', [
            'email' => $this->email,
            'password' => self::PASSWORD,
        ]);
        self::assertResponseStatusCodeSame(401);

        $this->assertTakenAway();
    }

    private function holdTheRoles(string $roles): void
    {
        OwnerConnection::beside($this->connection)->executeStatement(
            'UPDATE membership SET roles = CAST(:roles AS json) WHERE user_id = CAST(:id AS uuid)',
            ['id' => $this->userId, 'roles' => $roles],
        );
    }

    private function assertTakenAway(): void
    {
        $cookie = $this->realtimeCookie();
        $this->assertInstanceOf(Cookie::class, $cookie);
        $this->assertTrue($cookie->isCleared());
    }

    private function realtimeCookie(): ?Cookie
    {
        return \array_find(
            $this->client->getResponse()->headers->getCookies(),
            static fn (Cookie $cookie): bool => 'mercureAuthorization' === $cookie->getName(),
        );
    }

    private function signIn(): void
    {
        $this->request(Request::METHOD_POST, '/api/v1/backoffice/login', [
            'email' => $this->email,
            'password' => self::PASSWORD,
        ]);
        self::assertResponseIsSuccessful();
    }

    /** @param array<string, string>|null $body */
    private function request(string $method, string $path, ?array $body = null): void
    {
        $this->service(EntityManagerInterface::class)->clear();
        $this->client->request($method, $path, server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_ORIGIN' => 'http://localhost',
        ], content: null === $body ? null : \json_encode($body, JSON_THROW_ON_ERROR));
    }
}
