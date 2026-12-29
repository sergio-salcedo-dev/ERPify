<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Doctrine\DBAL\Connection;
use Erpify\Iam\Identity\Application\GenerateRecoveryCodes;
use Erpify\Iam\Identity\Application\NotifySecondStepNotices;
use Erpify\Iam\Identity\Application\Resource\RecoveryCodesResource;
use Erpify\Iam\Identity\Infrastructure\Controller\GenerateRecoveryCodesController;
use Erpify\Iam\Identity\Infrastructure\Http\GenerateRecoveryCodesRequest;
use Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine\DbalSecondStepNoticeDirectory;
use Erpify\Iam\Identity\Infrastructure\Security\CrockfordRecoveryCodeAlgorithm;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\AuthenticatesFunctionalRequests;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeedsAnOrganizationMember;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mime\Email;

/**
 * Recovery codes through the real routes and the real second step: a generation behind the password and a code of
 * the factor issues ten codes — also for a factor enabled before codes existed — shown once and retiring every earlier
 * code; a recovery code signs in once, lifts the second-step lock and zeroes the count; and its use is mailed to the
 * owner from the maintenance tick, never by the sign-in that spent it.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the route, the sign-in, the factor row and the tick's mail
 */
#[CoversClass(GenerateRecoveryCodesController::class)]
#[CoversClass(GenerateRecoveryCodesRequest::class)]
#[CoversClass(GenerateRecoveryCodes::class)]
#[CoversClass(RecoveryCodesResource::class)]
#[CoversClass(CrockfordRecoveryCodeAlgorithm::class)]
#[CoversClass(NotifySecondStepNotices::class)]
#[CoversClass(DbalSecondStepNoticeDirectory::class)]
final class RecoveryCodesFunctionalTest extends WebTestCase
{
    use AuthenticatesFunctionalRequests;
    use ResolvesContainerServices;
    use SeatsAnEnabledSecondFactor;
    use SeedsAnOrganizationMember;

    private const string GENERATE_ENDPOINT = '/api/v1/me/second-factor/recovery-codes';

    private const string LOGIN_ENDPOINT = '/api/v1/backoffice/login';

    private const string SESSION_PASSWORD = 'functional-password';

    private const string MEMBER_PASSWORD = 'the-password-of-a-two-step-member';

    private KernelBrowser $client;

    private string $userId = '';

    private string $email = '';

    #[Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();

        $this->userId = Uuid::generate();
        $this->email = \sprintf('two-step-recovery-%s@erpify.test', \str_replace('-', '', $this->userId));
    }

    protected function tearDown(): void
    {
        $connection = $this->service(Connection::class);
        OwnerConnection::beside($connection)->executeStatement(
            'DELETE FROM iam_session WHERE user_id = CAST(:id AS uuid)',
            ['id' => $this->userId],
        );
        OwnerConnection::beside($connection)->executeStatement(
            'DELETE FROM audit_log WHERE resource_id = CAST(:id AS uuid)',
            ['id' => $this->userId],
        );
        $this->forgetFactorOf($this->userId);
        $this->forgetTheOrganizationMember($this->userId, $this->email);

        parent::tearDown();
    }

    /**
     * A factor seated without codes is one enabled before they existed: the generation gives it its first ones.
     * Generating again — proven by one of the first codes — retires every code of the first issue.
     */
    public function testAGenerationIssuesTenCodesOnceAndRetiresEveryEarlierCode(): void
    {
        $this->signInBySession();
        $this->seatEnabledFactor($this->userId);

        $first = $this->generate($this->currentFactorCode());

        $this->assertSame(1, $this->mailsTitled('Your ERPify recovery codes were replaced'), 'the owner is told');
        $this->assertCount(10, $first);
        $this->assertSame(10, $this->recoveryCodesHeldBy($this->userId));
        $this->assertSame(1, $this->auditRowsOf($this->userId, 'SECOND_FACTOR_RECOVERY_CODES_GENERATED'));

        $second = $this->generate($first[0]);

        $this->assertSame([], \array_intersect($first, $second));
        $this->assertSame(10, $this->recoveryCodesHeldBy($this->userId), 'the old codes are gone, the new ones held');

        $this->sessionPost(self::GENERATE_ENDPOINT, [
            'currentPassword' => self::SESSION_PASSWORD,
            'code' => $first[1],
        ]);
        $this->assertStatus(Response::HTTP_FORBIDDEN, 'a code of the earlier issue no longer proves anything');
        $this->assertStringContainsString('invalid-second-factor-code', $this->content());
    }

    public function testAGenerationRequiresTheCodeAfterThePassword(): void
    {
        $this->signInBySession();
        $this->seatEnabledFactor($this->userId);

        $this->sessionPost(self::GENERATE_ENDPOINT, ['currentPassword' => 'not-the-password']);
        $this->assertStatus(Response::HTTP_FORBIDDEN);
        $this->assertStringContainsString('invalid-current-password', $this->content());

        $this->sessionPost(self::GENERATE_ENDPOINT, ['currentPassword' => self::SESSION_PASSWORD]);
        $this->assertStatus(Response::HTTP_FORBIDDEN);
        $this->assertStringContainsString('invalid-second-factor-code', $this->content());
        $this->assertSame(0, $this->recoveryCodesHeldBy($this->userId), 'nothing was issued');
    }

    public function testAGenerationWithoutAnEnabledFactorIsToldThereIsNone(): void
    {
        $this->signInBySession();

        $this->sessionPost(self::GENERATE_ENDPOINT, ['currentPassword' => self::SESSION_PASSWORD]);

        $this->assertStatus(Response::HTTP_CONFLICT);
        $this->assertStringContainsString('second-factor-not-enrolled', $this->content());
    }

    /**
     * The one in-product unlock besides an administrator's reset: a recovery code signs a locked identity in, lifts
     * the lock and zeroes the count. The request does no mail work; the owner is owed a notice, and only once.
     */
    public function testARecoveryCodeSignsInOnceAndLiftsTheLock(): void
    {
        $this->seedAnOrganizationMember($this->userId, $this->email, self::MEMBER_PASSWORD);
        $this->seatEnabledFactor($this->userId);
        $codes = $this->seatRecoveryCodes($this->userId);
        $this->lockSecondStepOf($this->userId);

        $this->signIn($codes[4] ?? '');

        $this->assertStatus(Response::HTTP_NO_CONTENT);
        $this->assertFalse($this->secondStepIsLocked($this->userId));
        $this->assertSame(0, $this->failedCodeAttemptsOf($this->userId));
        $this->assertSame(9, $this->recoveryCodesHeldBy($this->userId));
        $this->assertSame(1, $this->recoveryCodeNoticesOwedTo($this->userId));
        $this->assertSame(1, $this->auditRowsOf($this->userId, 'SECOND_FACTOR_RECOVERY_CODE_USED'));
        self::assertEmailCount(0, message: 'the sign-in that spent the code sends nothing');

        $this->signIn($codes[4] ?? '');

        $this->assertStatus(Response::HTTP_UNAUTHORIZED);
        $this->assertStringNotContainsString('second-factor-required', $this->content());
        $this->assertSame(1, $this->failedCodeAttemptsOf($this->userId), 'a spent code is refused and counted');
    }

    public function testTheUseOfARecoveryCodeIsMailedToTheOwnerFromTheMaintenanceTick(): void
    {
        $this->seedAnOrganizationMember($this->userId, $this->email, self::MEMBER_PASSWORD);
        $this->seatEnabledFactor($this->userId);
        $codes = $this->seatRecoveryCodes($this->userId);

        $this->signIn($codes[0] ?? '');
        $this->assertStatus(Response::HTTP_NO_CONTENT);

        $this->service(NotifySecondStepNotices::class)->notifyOwners();

        $this->assertSame(0, $this->recoveryCodeNoticesOwedTo($this->userId), 'the notice discharged the use');
        $this->assertSame(1, $this->mailsTitled('A recovery code was used on your ERPify account'));
    }

    /**
     * The mails the container's mailer recorded since the last request that carry `$subject` and are addressed to
     * this test's identity — other identities' notices may go out from the same tick.
     */
    private function mailsTitled(string $subject): int
    {
        return \count(\array_filter(
            self::getMailerMessages(),
            fn (object $message): bool => $message instanceof Email
                && $subject === $message->getSubject()
                && $this->email === ($message->getTo()[0] ?? null)?->getAddress(),
        ));
    }

    /**
     * @return list<string>
     */
    private function generate(string $code): array
    {
        $this->sessionPost(self::GENERATE_ENDPOINT, ['currentPassword' => self::SESSION_PASSWORD, 'code' => $code]);

        $this->assertStatus(Response::HTTP_CREATED);
        $this->assertStringContainsString(
            'no-store',
            (string) $this->client->getResponse()->headers->get('Cache-Control'),
        );
        $decoded = \json_decode($this->content(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);
        $resource = $decoded['data'] ?? null;
        $this->assertIsArray($resource);
        $codes = $resource['recoveryCodes'] ?? null;
        $this->assertIsArray($codes);

        return \array_values(\array_filter($codes, \is_string(...)));
    }

    private function signInBySession(): void
    {
        $this->authenticateAs($this->client, $this->email, [Role::VIEWER->value]);
        $id = $this->service(Connection::class)->fetchOne(
            'SELECT id FROM identity_user WHERE email = :email',
            ['email' => $this->email],
        );
        $this->assertIsString($id);
        $this->userId = $id;
    }

    private function signIn(string $code): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->request(
            Request::METHOD_POST,
            self::LOGIN_ENDPOINT,
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_ORIGIN' => 'http://localhost',
            ],
            content: \json_encode(
                ['email' => $this->email, 'password' => self::MEMBER_PASSWORD, 'code' => $code],
                JSON_THROW_ON_ERROR,
            ),
        );
    }

    /**
     * @param array<string, string> $body
     */
    private function sessionPost(string $path, array $body): void
    {
        $this->client->request(
            Request::METHOD_POST,
            $path,
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            content: \json_encode($body, JSON_THROW_ON_ERROR),
        );
    }

    private function content(): string
    {
        return (string) $this->client->getResponse()->getContent();
    }

    private function assertStatus(int $expected, string $message = ''): void
    {
        $response = $this->client->getResponse();
        $this->assertSame($expected, $response->getStatusCode(), $message . ' ' . $response->getContent());
    }
}
