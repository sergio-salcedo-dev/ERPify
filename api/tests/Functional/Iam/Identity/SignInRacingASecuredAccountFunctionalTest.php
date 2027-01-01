<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Application\SecureAccount;
use Erpify\Iam\Identity\Application\TotpSecretVault;
use Erpify\Iam\Identity\Domain\Entity\PasswordResetToken;
use Erpify\Iam\Identity\Domain\Entity\RecoverySecret;
use Erpify\Iam\Identity\Domain\Entity\TotpFactor;
use Erpify\Iam\Identity\Domain\Repository\PasswordResetTokenRepository;
use Erpify\Iam\Identity\Domain\Repository\RecoverySecretRepository;
use Erpify\Iam\Identity\Domain\Repository\TotpFactorRepository;
use Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine\DbalSessionSubjectLock;
use Erpify\Iam\Identity\Infrastructure\Security\SecurityUser;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Token\Domain\SingleUseToken;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Http\WhenAdmitted;
use Erpify\Tests\Double\Http\WhileSigningIn;
use Erpify\Tests\Functional\AuthenticatesFunctionalRequests;
use Erpify\Tests\Functional\Iam\RunsARivalProcess;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * Whoever holds the account is in the middle of a request that ends signed in when the operator secures it, from
 * another process, after the request proved what it had to prove. However that request answers, nobody is signed in
 * afterwards and the password nobody knows stays.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") every path that signs somebody in, each seated as its own aggregate
 */
#[CoversClass(SecureAccount::class)]
#[CoversClass(SecurityUser::class)]
#[CoversClass(DbalSessionSubjectLock::class)]
final class SignInRacingASecuredAccountFunctionalTest extends WebTestCase
{
    use AuthenticatesFunctionalRequests;
    use ResolvesContainerServices;
    use RunsARivalProcess;
    use SeatsAnEnabledSecondFactor;

    private const string EMAIL = 'taken-over@erpify.test';

    private const string PASSWORD = 'functional-password';

    private const string NEW_PASSWORD = 'chosen-by-the-intruder';

    private KernelBrowser $client;

    private Connection $owner;

    private string $person;

    private bool $secured = false;

    #[Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->owner = OwnerConnection::beside($this->service(Connection::class));
        $this->empty();
        $this->authenticateAs($this->client, self::EMAIL, [Role::VIEWER->value]);

        $person = $this->owner->fetchOne('SELECT id FROM identity_user WHERE email = ?', [self::EMAIL]);
        $this->assertIsString($person);
        $this->person = $person;
    }

    protected function tearDown(): void
    {
        $this->empty();
        parent::tearDown();
    }

    /**
     * @param class-string<LoginSuccessEvent|MessageEvent>|null $moment
     */
    #[Test]
    #[DataProvider('provideNobodyIsSignedInByARequestTheAccountWasSecuredUnderCases')]
    public function nobodyIsSignedInByARequestTheAccountWasSecuredUnder(string $path, ?string $moment): void
    {
        $body = match ($path) {
            '/api/v1/backoffice/login' => ['email' => self::EMAIL, 'password' => self::PASSWORD],
            '/api/v1/me/password' => ['currentPassword' => self::PASSWORD, 'newPassword' => self::NEW_PASSWORD],
            '/api/v1/backoffice/reset-password' => [
                'token' => $this->sendResetLink(),
                'password' => self::NEW_PASSWORD,
            ],
            '/api/v1/backoffice/recovery/redeem' => ['secret' => $this->mintRecoverySecret()],
            default => ['code' => $this->codeOfAPendingFactor()],
        };
        $this->service(EntityManagerInterface::class)->clear();
        $this->secureItMeanwhile($moment);

        $this->client->request(
            Request::METHOD_POST,
            $path,
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_ORIGIN' => 'http://localhost',
                'HTTP_X_CSRF_TOKEN' => 'a-32-char-stateless-csrf-nonce!!',
            ],
            content: \json_encode($body, JSON_THROW_ON_ERROR),
        );

        $answer = $this->client->getResponse()->getStatusCode() . ' ' . $this->client->getResponse()->getContent();
        $this->assertTrue($this->secured, 'the request never reached the moment it was to be secured at: ' . $answer);
        $this->assertSame(
            'unknown',
            $this->owner->fetchOne('SELECT password_hash FROM identity_user WHERE id = ?', [$this->person]),
            $answer,
        );
        $this->assertSame(
            [],
            $this->owner->fetchFirstColumn(
                "SELECT id FROM iam_session WHERE user_id = ? AND status = 'ACTIVE'",
                [$this->person],
            ),
            $answer,
        );

        $this->assertFalse(
            null === $moment && $this->service(TotpFactorRepository::class)->hasEnabledFactor($this->person),
            'a factor the intruder holds would keep the owner out',
        );

        $this->service(EntityManagerInterface::class)->clear();
        $this->client->request(Request::METHOD_GET, '/api/v1/me', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(401);
    }

    /**
     * @return iterable<string, array{string, class-string<LoginSuccessEvent|MessageEvent>|null}>
     */
    public static function provideNobodyIsSignedInByARequestTheAccountWasSecuredUnderCases(): iterable
    {
        yield 'a sign-in by password' => ['/api/v1/backoffice/login', LoginSuccessEvent::class];
        yield 'a change of password' => ['/api/v1/me/password', MessageEvent::class];
        yield 'a reset link' => ['/api/v1/backoffice/reset-password', MessageEvent::class];
        yield 'a recovery secret' => ['/api/v1/backoffice/recovery/redeem', LoginSuccessEvent::class];
        yield 'a second factor, once it is on' => ['/api/v1/me/second-factor/totp/confirm', MessageEvent::class];
        yield 'a second factor, before it is on' => ['/api/v1/me/second-factor/totp/confirm', null];
    }

    /**
     * @param class-string<LoginSuccessEvent|MessageEvent>|null $moment `null` for before its controller runs
     */
    private function secureItMeanwhile(?string $moment): void
    {
        $secure = function (): void {
            $this->assertSame('done', $this->outcomeOf($this->rival('secure', null, $this->person)));
            $this->secured = true;
        };

        null === $moment
            ? $this->service(WhenAdmitted::class)->meanwhile($secure)
            : $this->service(WhileSigningIn::class)->meanwhile($moment, $secure);
    }

    private function sendResetLink(): string
    {
        $id = Uuid::generate();
        $generated = SingleUseToken::mint($this->service(Clock::class)->now()->modify('+1 hour'));
        $this->service(PasswordResetTokenRepository::class)->save(
            PasswordResetToken::issue($id, $this->person, $generated->token),
        );

        return $id . '.' . $generated->plaintext();
    }

    private function mintRecoverySecret(): string
    {
        $generated = RecoverySecret::mint($this->person, $this->service(Clock::class)->now());
        $this->service(RecoverySecretRepository::class)->save($generated->secret);

        return $generated->plaintext();
    }

    private function codeOfAPendingFactor(): string
    {
        $scopeId = Uuid::generate();
        $sealed = $this->service(TotpSecretVault::class)->seal($scopeId, $this->person, self::FACTOR_SECRET);
        $this->service(TotpFactorRepository::class)->save(TotpFactor::enrol(
            Uuid::generate(),
            $this->person,
            $scopeId,
            $sealed,
            $this->service(Clock::class)->now(),
        ));

        return $this->currentFactorCode();
    }

    private function empty(): void
    {
        $this->owner->executeStatement(
            'TRUNCATE iam_session, membership, organization, identity_user, identity_recovery_secret, '
            . 'identity_password_reset_token, identity_totp_factor, event_store, audit_log CASCADE',
        );
    }
}
