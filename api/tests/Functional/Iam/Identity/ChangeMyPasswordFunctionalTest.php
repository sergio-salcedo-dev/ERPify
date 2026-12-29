<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Doctrine\DBAL\Connection;
use Erpify\Iam\Identity\Infrastructure\Controller\ChangeMyPasswordController;
use Erpify\Iam\Identity\Infrastructure\Http\ChangeMyPasswordRequest;
use Erpify\Iam\Identity\Infrastructure\Security\PasswordHasher;
use Erpify\Iam\Identity\Infrastructure\Security\ReauthenticateDevice;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\AssertsSessionIdRotation;
use Erpify\Tests\Functional\AuthenticatesFunctionalRequests;
use Erpify\Tests\Functional\SeedsAnOrganizationMember;
use Erpify\Tests\Support\Database\OwnerConnection;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\RawMessage;

/**
 * The credential change driven over a real request through the real firewall, which is the only way the
 * controller is executed at all: the unit suite reaches the use case with in-memory doubles, and the step
 * after the commit is the framework's own programmatic login, which needs a resolved firewall.
 *
 * What this class deliberately does NOT assert is the freshly minted session. Under `KernelBrowser` the
 * programmatic login runs but its listeners do not, so no session is minted here whatever the store does —
 * measured, not assumed: a fixture that refused every write recorded zero refusals, which means an
 * assertion of "no session survives" would have been satisfied by a mint that never ran. That is a vacuous
 * green, so it was removed rather than kept. The mint itself belongs to
 * `features/backoffice/identity/change_password.feature`, which drives real HTTP and asserts exactly one
 * surviving session, neither of the two that existed before — at the cost that Behat contributes nothing to
 * the coverage report.
 *
 * The **containment** of a failed re-login is no longer this controller's branch to cover: it belongs to
 * `ReauthenticateDeviceBestEffort`, shared by the three flows that re-authenticate post-commit, and is pinned
 * there — swallowed, logged `critical`, no session minted — by `ReauthenticateDeviceBestEffortTest`. The wall
 * that runs before the mint is pinned by `ReauthenticateDeviceTest`. Both are unit tests over real
 * collaborators, so neither depends on a firewall this harness cannot give them.
 *
 * @internal
 */
#[CoversClass(ChangeMyPasswordController::class)]
#[CoversClass(ChangeMyPasswordRequest::class)]
#[CoversClass(ReauthenticateDevice::class)]
#[CoversClass(PasswordHasher::class)]
final class ChangeMyPasswordFunctionalTest extends WebTestCase
{
    use AssertsSessionIdRotation;
    use AuthenticatesFunctionalRequests;
    use SeedsAnOrganizationMember;

    /** A dedicated identity, so replacing its credential cannot disturb the shared functional users. */
    private const string EMAIL = 'change-my-password@erpify.test';

    private const string CURRENT_PASSWORD = 'functional-password';

    private const string NEW_PASSWORD = 'a-brand-new-strong-password';

    private const string ENDPOINT = '/api/v1/me/password';

    private const string LOGIN_ENDPOINT = '/api/v1/backoffice/login';

    public function testItReplacesTheCredentialAndRevokesTheSessionThatAskedForIt(): void
    {
        $client = self::createClient();
        $this->purgeIdentity();
        $this->authenticateAs($client, self::EMAIL, [Role::VIEWER->value]);

        $before = $this->storedHash();
        // Without this the revocation assertion below could pass over an arrangement that seated nothing.
        $this->assertSame(1, $this->activeSessionCount(), 'the caller must start with a live session');

        $this->postChange($client);

        $this->assertSame(
            Response::HTTP_NO_CONTENT,
            $client->getResponse()->getStatusCode(),
            (string) $client->getResponse()->getContent(),
        );
        $this->assertNotSame($before, $this->storedHash(), 'the stored credential must actually have moved');
        $this->assertSame('REVOKED', $this->statusOfTheSeatedSession(), 'the change revokes every session it found');
        $this->assertSame(1, $this->activeSessionCount(), 'and signs the asking device back in, alone');
    }

    /**
     * The change re-authenticates the device it was asked from, so the session id that device held — the one an
     * attacker who fixed it before the victim signed in would also hold — must not carry the new login.
     *
     * Signed in through the real `json_login` and seeded as an organization member, unlike the cases above:
     * `loginUser` runs no authenticator, and an identity with no membership cannot be minted a session, whose
     * fail-closed path drops the native session and regenerates its id by itself — which is a rotation this
     * assertion would credit to the re-login.
     */
    public function testTheReauthenticatedDeviceIsHandedASessionIdItDidNotHold(): void
    {
        $client = self::createClient();
        $client->disableReboot();

        $userId = Uuid::generate();
        $email = \sprintf('rotation-%s@erpify.test', \str_replace('-', '', $userId));
        $this->seedAnOrganizationMember($userId, $email, self::CURRENT_PASSWORD);

        try {
            $client->request(
                Request::METHOD_POST,
                self::LOGIN_ENDPOINT,
                server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ORIGIN' => 'http://localhost'],
                content: (string) \json_encode(['email' => $email, 'password' => self::CURRENT_PASSWORD]),
            );
            $this->assertTrue($client->getResponse()->isSuccessful(), (string) $client->getResponse()->getContent());
            $held = $this->sessionIdHeldBy($client);

            $this->postChange($client);

            $this->assertSame(
                Response::HTTP_NO_CONTENT,
                $client->getResponse()->getStatusCode(),
                (string) $client->getResponse()->getContent(),
            );
            $this->assertSessionIdRotatedAwayFrom($client, $held);
        } finally {
            OwnerConnection::beside($this->functionalConnection())->executeStatement(
                'DELETE FROM iam_session WHERE user_id = CAST(:id AS uuid)',
                ['id' => $userId],
            );
            $this->forgetTheOrganizationMember($userId, $email);
        }
    }

    /**
     * Suspended while the security notice is being sent, which is the window between the committed change and the
     * sign-in after it. One suspended any earlier is refused before the route runs.
     */
    public function testAPersonSuspendedMeanwhileIsToldThatNoSessionWasOpened(): void
    {
        $client = self::createClient();
        $client->disableReboot();

        $userId = Uuid::generate();
        $email = \sprintf('meanwhile-%s@erpify.test', \str_replace('-', '', $userId));
        $this->seedAnOrganizationMember($userId, $email, self::CURRENT_PASSWORD);
        $owner = OwnerConnection::beside($this->functionalConnection());

        self::getContainer()->set('mailer.mailer', new class ($owner, $userId) implements MailerInterface {
            public function __construct(private readonly Connection $owner, private readonly string $userId)
            {
            }

            public function send(RawMessage $message, ?Envelope $envelope = null): void
            {
                $this->owner->executeStatement(
                    "UPDATE membership SET status = 'SUSPENDED' WHERE user_id = CAST(:id AS uuid)",
                    ['id' => $this->userId],
                );
            }
        });

        try {
            $client->request(
                Request::METHOD_POST,
                self::LOGIN_ENDPOINT,
                server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ORIGIN' => 'http://localhost'],
                content: (string) \json_encode(['email' => $email, 'password' => self::CURRENT_PASSWORD]),
            );
            $this->assertTrue($client->getResponse()->isSuccessful(), (string) $client->getResponse()->getContent());

            $this->postChange($client);

            $this->assertSame(Response::HTTP_OK, $client->getResponse()->getStatusCode());
            $this->assertJsonStringEqualsJsonString(
                '{"data":{"reason":"access-suspended"}}',
                (string) $client->getResponse()->getContent(),
            );
        } finally {
            $owner->executeStatement('DELETE FROM iam_session WHERE user_id = CAST(:id AS uuid)', ['id' => $userId]);
            $this->forgetTheOrganizationMember($userId, $email);
        }
    }

    public function testAWrongCurrentPasswordIsRefusedWithoutTouchingTheCredential(): void
    {
        $client = self::createClient();
        $this->purgeIdentity();
        $this->authenticateAs($client, self::EMAIL, [Role::VIEWER->value]);

        $before = $this->storedHash();

        $this->postChange($client, current: 'not-the-current-password');

        $this->assertSame(
            Response::HTTP_FORBIDDEN,
            $client->getResponse()->getStatusCode(),
            (string) $client->getResponse()->getContent(),
        );
        $this->assertStringContainsString(
            'invalid-current-password',
            (string) $client->getResponse()->getContent(),
        );
        $this->assertSame($before, $this->storedHash(), 'a refused attempt must leave the credential alone');
        $this->assertSame(1, $this->activeSessionCount(), 'and must not evict the caller it refused');
    }

    /**
     * This suite shares one database and does not roll back, so an identity left behind by an earlier run
     * carries the credential that run replaced — and the test would then submit a current password that is no
     * longer current. Deleting it makes {@see authenticateAs} recreate the row with a known credential, which
     * is what makes these tests repeatable rather than green exactly once.
     */
    private function purgeIdentity(): void
    {
        $connection = $this->functionalConnection();

        $id = $connection->fetchOne('SELECT id FROM identity_user WHERE email = :email', ['email' => self::EMAIL]);

        if (!\is_string($id)) {
            return;
        }

        OwnerConnection::beside($connection)->executeStatement(
            'DELETE FROM iam_session WHERE user_id = CAST(:id AS uuid)',
            ['id' => $id],
        );
        $connection->executeStatement('DELETE FROM identity_user WHERE id = CAST(:id AS uuid)', ['id' => $id]);
    }

    private function postChange(KernelBrowser $client, string $current = self::CURRENT_PASSWORD): void
    {
        $client->request(
            Request::METHOD_POST,
            self::ENDPOINT,
            server: ['CONTENT_TYPE' => 'application/json'],
            content: (string) \json_encode([
                'currentPassword' => $current,
                'newPassword' => self::NEW_PASSWORD,
            ]),
        );
    }

    private function storedHash(): string
    {
        $hash = $this->functionalConnection()->fetchOne(
            'SELECT password_hash FROM identity_user WHERE email = :email',
            ['email' => self::EMAIL],
        );
        $this->assertIsString($hash);

        return $hash;
    }

    private function activeSessionCount(): int
    {
        $userId = $this->functionalConnection()->fetchOne(
            'SELECT id FROM identity_user WHERE email = :email',
            ['email' => self::EMAIL],
        );
        $this->assertIsString($userId);

        $count = OwnerConnection::beside($this->functionalConnection())->fetchOne(
            "SELECT count(*) FROM iam_session WHERE user_id = CAST(:id AS uuid) AND status = 'ACTIVE'",
            ['id' => $userId],
        );
        $this->assertIsNumeric($count);

        return (int) $count;
    }
}
