<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use DateInterval;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Application\ProveActorPassword;
use Erpify\Iam\Identity\Application\ProveCurrentPassword;
use Erpify\Iam\Identity\Application\ProveSecondStepAtSignIn;
use Erpify\Iam\Identity\Domain\Entity\PasswordResetToken;
use Erpify\Iam\Identity\Domain\Entity\RecoverySecret;
use Erpify\Iam\Identity\Domain\Repository\PasswordResetTokenRepository;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Token\Domain\SingleUseToken;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\AuthenticatesFunctionalRequests;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeedsAnOrganizationMember;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The second step on every other path that reaches a credential, through the real routes: the reset link and the
 * recovery secret reach the second step and never past it — without the code nothing they guard is spent — and
 * every route that re-proves a password requires the code too, the password change and an act of administrative
 * authority among them.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") four flows, each seeded through its own aggregate and repository
 */
#[CoversClass(ProveSecondStepAtSignIn::class)]
#[CoversClass(ProveCurrentPassword::class)]
#[CoversClass(ProveActorPassword::class)]
final class SecondStepCredentialFlowsFunctionalTest extends WebTestCase
{
    use AuthenticatesFunctionalRequests;
    use ResolvesContainerServices;
    use SeatsAnEnabledSecondFactor;
    use SeedsAnOrganizationMember;

    private const string PASSWORD = 'the-password-of-a-two-step-member';

    private const string SESSION_PASSWORD = 'functional-password';

    private const string CSRF_TOKEN = 'a-32-char-stateless-csrf-nonce!!';

    /** Stands in a data provider's body for the signed-in identity's own address, known only once it signs in. */
    private const string SELF = '<self>';

    private KernelBrowser $client;

    private string $userId = '';

    private string $email = '';

    #[Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();

        $this->userId = Uuid::generate();
        $this->email = \sprintf('two-step-flows-%s@erpify.test', \str_replace('-', '', $this->userId));
    }

    protected function tearDown(): void
    {
        $connection = $this->service(Connection::class);

        foreach (['identity_password_reset_token', 'identity_recovery_secret', 'iam_session'] as $table) {
            OwnerConnection::beside($connection)->executeStatement(
                \sprintf('DELETE FROM %s WHERE user_id = CAST(:id AS uuid)', $table),
                ['id' => $this->userId],
            );
        }

        OwnerConnection::beside($connection)->executeStatement(
            'DELETE FROM audit_log WHERE resource_id = CAST(:id AS uuid)',
            ['id' => $this->userId],
        );
        $this->forgetFactorOf($this->userId);
        $this->forgetTheOrganizationMember($this->userId, $this->email);

        parent::tearDown();
    }

    public function testAResetLinkWithoutTheCodeSpendsNothingAndWithItCompletes(): void
    {
        $this->seedAnOrganizationMember($this->userId, $this->email, self::PASSWORD);
        $this->seatEnabledFactor($this->userId);
        $token = $this->issueResetToken();
        $before = $this->storedHash();
        $body = ['token' => $token, 'password' => 'a-replacement-for-the-two-step-password'];

        $this->anonymousPost('/api/v1/backoffice/reset-password', $body);

        $this->assertStatus(Response::HTTP_UNAUTHORIZED);
        $this->assertStringContainsString('second-factor-required', $this->content());
        $this->assertSame($before, $this->storedHash(), 'the password is not changed without the code');
        $this->assertSame(1, $this->rowsOf('identity_password_reset_token'), 'and the link is not spent');

        $this->anonymousPost('/api/v1/backoffice/reset-password', [...$body, 'code' => $this->currentFactorCode()]);

        $this->assertStatus(Response::HTTP_NO_CONTENT);
        $this->assertNotSame($before, $this->storedHash());
    }

    public function testAResetLinkWithARefusedCodeSpendsNothingAndCountsTheRefusal(): void
    {
        $this->seedAnOrganizationMember($this->userId, $this->email, self::PASSWORD);
        $this->seatEnabledFactor($this->userId);
        $before = $this->storedHash();

        $this->anonymousPost('/api/v1/backoffice/reset-password', [
            'token' => $this->issueResetToken(),
            'password' => 'a-replacement-for-the-two-step-password',
            'code' => $this->wrongFactorCode(),
        ]);

        $this->assertStatus(Response::HTTP_UNAUTHORIZED);
        $this->assertStringNotContainsString('second-factor-required', $this->content());
        $this->assertSame($before, $this->storedHash(), 'the password is not changed behind a refused code');
        $this->assertSame(1, $this->rowsOf('identity_password_reset_token'), 'and the link survives');
        $this->assertSame(1, $this->failedCodeAttemptsOf($this->userId), 'the refusal is counted');
    }

    /**
     * Only an accepted code resets the count. A reset link or a recovery secret presented without a code reaches the
     * second step and stops there, leaving the count where it was.
     */
    public function testAResetOrARedemptionWithoutACodeLeavesTheCountWhereItWas(): void
    {
        $this->seedAnOrganizationMember($this->userId, $this->email, self::PASSWORD);
        $this->seatEnabledFactor($this->userId);
        $this->service(Connection::class)->executeStatement(
            'UPDATE identity_totp_factor SET failed_code_attempts = 4 WHERE user_id = CAST(:id AS uuid)',
            ['id' => $this->userId],
        );

        $this->anonymousPost('/api/v1/backoffice/reset-password', [
            'token' => $this->issueResetToken(),
            'password' => 'a-replacement-for-the-two-step-password',
        ]);
        $this->assertStatus(Response::HTTP_UNAUTHORIZED);

        $this->anonymousPost('/api/v1/backoffice/recovery/redeem', ['secret' => $this->mintRecoverySecret()]);
        $this->assertStatus(Response::HTTP_UNAUTHORIZED);

        $this->assertSame(4, $this->failedCodeAttemptsOf($this->userId));
    }

    public function testARecoverySecretWithoutTheCodeEstablishesNothingAndWithItRedeems(): void
    {
        $this->seedAnOrganizationMember($this->userId, $this->email, self::PASSWORD);
        $this->seatEnabledFactor($this->userId);
        $secret = $this->mintRecoverySecret();

        $this->anonymousPost('/api/v1/backoffice/recovery/redeem', ['secret' => $secret]);

        $this->assertStatus(Response::HTTP_UNAUTHORIZED);
        $this->assertStringContainsString('second-factor-required', $this->content());
        $this->assertSame(1, $this->rowsOf('identity_recovery_secret'), 'the secret stays live');
        $this->assertSame(0, $this->rowsOf('iam_session'), 'and no session is established');

        $this->anonymousPost('/api/v1/backoffice/recovery/redeem', [
            'secret' => $secret,
            'code' => $this->wrongFactorCode(),
        ]);

        $this->assertStatus(Response::HTTP_UNAUTHORIZED);
        $this->assertSame(1, $this->failedCodeAttemptsOf($this->userId), 'a refused code is counted there too');
        $this->assertSame(1, $this->rowsOf('identity_recovery_secret'));

        $this->anonymousPost('/api/v1/backoffice/recovery/redeem', [
            'secret' => $secret,
            'code' => $this->currentFactorCode(),
        ]);

        $this->assertStatus(Response::HTTP_NO_CONTENT);
        $this->assertSame(0, $this->rowsOf('identity_recovery_secret'));
    }

    public function testChangingThePasswordRequiresTheCodeAfterThePassword(): void
    {
        $this->authenticateAs($this->client, $this->email, [Role::VIEWER->value]);
        $this->userId = $this->identityIdOf($this->email);
        $this->seatEnabledFactor($this->userId);
        $before = $this->storedHash();
        $body = ['currentPassword' => self::SESSION_PASSWORD, 'newPassword' => 'a-brand-new-two-step-password'];

        $this->sessionRequest(Request::METHOD_POST, '/api/v1/me/password', $body);

        $this->assertStatus(Response::HTTP_FORBIDDEN);
        $this->assertStringContainsString('invalid-second-factor-code', $this->content());
        $this->assertSame($before, $this->storedHash());

        $body['code'] = $this->currentFactorCode();
        $this->sessionRequest(Request::METHOD_POST, '/api/v1/me/password', $body);

        $this->assertStatus(Response::HTTP_NO_CONTENT);
        $this->assertNotSame($before, $this->storedHash());
    }

    public function testAnActOfAuthorityRequiresTheActorsCode(): void
    {
        $this->authenticateAs($this->client, $this->email, [Role::ADMIN->value]);
        $this->userId = $this->identityIdOf($this->email);
        $this->seatEnabledFactor($this->userId);

        // The target is never reached: the proof refuses before the use case looks anybody up.
        $this->sessionRequest(Request::METHOD_PATCH, '/api/v1/backoffice/users/' . Uuid::generate() . '/roles', [
            'roles' => [Role::VIEWER->value],
            'currentPassword' => self::SESSION_PASSWORD,
            'code' => $this->wrongFactorCode(),
        ]);

        $this->assertStatus(Response::HTTP_FORBIDDEN);
        $this->assertStringContainsString('invalid-second-factor-code', $this->content());
        $this->assertSame(1, $this->failedCodeAttemptsOf($this->userId), "the actor's refusal is counted");
    }

    /**
     * Every other route that re-proves a password accepts the right code after it: the proof passes — the code
     * becomes the factor's last accepted step — and whatever the route answers next is the act's own answer, never
     * `invalid-second-factor-code`. Targets that do not exist are enough, since the proof runs before any lookup.
     *
     * @param array<string, mixed> $body
     */
    #[DataProvider('provideEveryReProofAcceptsTheRightCodeCases')]
    public function testEveryReProofAcceptsTheRightCode(string $method, string $path, array $body, string $role): void
    {
        $this->authenticateAs($this->client, $this->email, [$role]);
        $this->userId = $this->identityIdOf($this->email);
        $this->seatEnabledFactor($this->userId);
        $body = [...$body, 'currentPassword' => self::SESSION_PASSWORD, 'code' => $this->currentFactorCode()];

        $this->sessionRequest($method, $path, \array_map(
            fn (mixed $value): mixed => self::SELF === $value ? $this->email : $value,
            $body,
        ));

        $this->assertStringNotContainsString('invalid-second-factor-code', $this->content());
        $this->assertSame($this->currentFactorStep(), $this->lastAcceptedStepOf($this->userId));
        $this->assertSame(0, $this->failedCodeAttemptsOf($this->userId));
    }

    /**
     * @return iterable<string, array{string, string, array<string, mixed>, string}>
     */
    public static function provideEveryReProofAcceptsTheRightCodeCases(): iterable
    {
        $absent = '0190f500-0000-7000-8000-00000000c0de';

        yield 'iam_me_mint_recovery_secret' => [
            Request::METHOD_POST,
            '/api/v1/me/recovery-secret',
            [],
            Role::VIEWER->value,
        ];
        yield 'iam_me_revoke_recovery_secret' => [
            Request::METHOD_POST,
            '/api/v1/me/recovery-secret/revoke',
            [],
            Role::VIEWER->value,
        ];
        yield 'backoffice_invitation_create (ADMIN)' => [
            Request::METHOD_POST,
            '/api/v1/backoffice/invitations',
            ['email' => self::SELF, 'roles' => [Role::ADMIN->value]],
            Role::ADMIN->value,
        ];
        yield 'backoffice_user_change_status' => [
            Request::METHOD_PATCH,
            '/api/v1/backoffice/users/' . $absent . '/status',
            ['status' => 'SUSPENDED'],
            Role::ADMIN->value,
        ];
        yield 'backoffice_user_erase' => [
            Request::METHOD_POST,
            '/api/v1/backoffice/users/' . $absent . '/erase',
            [],
            Role::ADMIN->value,
        ];
        yield 'backoffice_user_remove' => [
            Request::METHOD_POST,
            '/api/v1/backoffice/users/' . $absent . '/remove',
            [],
            Role::ADMIN->value,
        ];
        yield 'documents_erase' => [
            Request::METHOD_POST,
            '/api/v1/documents/' . $absent . '/erase',
            ['reason' => 'uploaded_in_error'],
            Role::ADMIN->value,
        ];
        yield 'documents_series_erase' => [
            Request::METHOD_POST,
            '/api/v1/documents/series/' . $absent . '/erase',
            ['reason' => 'uploaded_in_error'],
            Role::ADMIN->value,
        ];
    }

    private function lastAcceptedStepOf(string $userId): int
    {
        $step = $this->service(Connection::class)->fetchOne(
            'SELECT last_accepted_step FROM identity_totp_factor WHERE user_id = CAST(:id AS uuid)',
            ['id' => $userId],
        );
        $this->assertIsNumeric($step);

        return (int) $step;
    }

    private function issueResetToken(): string
    {
        $generated = SingleUseToken::mint($this->service(Clock::class)->now()->add(new DateInterval('PT1H')));
        $tokenId = Uuid::generate();
        $this->service(PasswordResetTokenRepository::class)->save(
            PasswordResetToken::issue($tokenId, $this->userId, $generated->token),
        );

        return $tokenId . '.' . $generated->plaintext();
    }

    private function mintRecoverySecret(): string
    {
        $generated = RecoverySecret::mint($this->userId, $this->service(Clock::class)->now());
        $generated->secret->pullDomainEvents();

        $entityManager = $this->service(EntityManagerInterface::class);
        $entityManager->persist($generated->secret);
        $entityManager->flush();
        $entityManager->clear();

        return $generated->plaintext();
    }

    /**
     * @param array<string, mixed> $body
     */
    private function anonymousPost(string $path, array $body): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->request(
            Request::METHOD_POST,
            $path,
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_ORIGIN' => 'http://localhost',
                'HTTP_X_CSRF_TOKEN' => self::CSRF_TOKEN,
            ],
            content: \json_encode($body, JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @param array<string, mixed> $body
     */
    private function sessionRequest(string $method, string $path, array $body): void
    {
        $this->client->request(
            $method,
            $path,
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            content: \json_encode($body, JSON_THROW_ON_ERROR),
        );
    }

    private function identityIdOf(string $email): string
    {
        $id = $this->service(Connection::class)->fetchOne(
            'SELECT id FROM identity_user WHERE email = :email',
            ['email' => $email],
        );
        $this->assertIsString($id);

        return $id;
    }

    private function storedHash(): string
    {
        $hash = $this->service(Connection::class)->fetchOne(
            'SELECT password_hash FROM identity_user WHERE id = CAST(:id AS uuid)',
            ['id' => $this->userId],
        );
        $this->assertIsString($hash);

        return $hash;
    }

    private function rowsOf(string $table): int
    {
        $count = $this->service(Connection::class)->fetchOne(
            \sprintf('SELECT count(*) FROM %s WHERE user_id = CAST(:id AS uuid)', $table),
            ['id' => $this->userId],
        );
        $this->assertIsNumeric($count);

        return (int) $count;
    }

    private function content(): string
    {
        return (string) $this->client->getResponse()->getContent();
    }

    private function assertStatus(int $expected): void
    {
        $response = $this->client->getResponse();
        $this->assertSame($expected, $response->getStatusCode(), (string) $response->getContent());
    }
}
