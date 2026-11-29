<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Doctrine\DBAL\Connection;
use Erpify\Iam\Identity\Domain\Entity\TotpFactor;
use Erpify\Iam\Identity\Infrastructure\Security\SecondStepLoginGate;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\ComparesOpaqueRefusals;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeedsAnOrganizationMember;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The sign-in of an identity with an enabled second factor, through the real firewall, gate and database: a correct
 * password alone answers `second-factor-required` and leaves nothing admitted behind it; an accepted code signs the
 * device in; a refused code answers exactly what a wrong password answers and is counted; and the tenth consecutive
 * refusal locks the second step, after which even the right code is refused. An identity without a factor ignores
 * a code it was never asked for.
 *
 * Every test seeds its own organization member, so no factor row or refusal count crosses into another test.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the firewall, the factor row, the session registry and the trail
 */
#[CoversClass(SecondStepLoginGate::class)]
final class LoginSecondStepFunctionalTest extends WebTestCase
{
    use ComparesOpaqueRefusals;
    use ResolvesContainerServices;
    use SeatsAnEnabledSecondFactor;
    use SeedsAnOrganizationMember;

    private const string LOGIN_PATH = '/api/v1/backoffice/login';

    private const string PASSWORD = 'the-password-of-a-two-step-member';

    private KernelBrowser $client;

    private string $userId = '';

    private string $email = '';

    #[Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();

        $this->userId = Uuid::generate();
        $this->email = \sprintf('two-step-login-%s@erpify.test', \str_replace('-', '', $this->userId));
        $this->seedAnOrganizationMember($this->userId, $this->email, self::PASSWORD);
    }

    protected function tearDown(): void
    {
        $connection = $this->service(Connection::class);
        $connection->executeStatement(
            'DELETE FROM iam_session WHERE user_id = CAST(:id AS uuid)',
            ['id' => $this->userId],
        );
        $connection->executeStatement(
            'DELETE FROM audit_log WHERE resource_id = CAST(:id AS uuid)',
            ['id' => $this->userId],
        );
        $this->forgetFactorOf($this->userId);
        $this->forgetTheOrganizationMember($this->userId, $this->email);

        parent::tearDown();
    }

    public function testACorrectPasswordAloneAnswersSecondFactorRequiredAndAdmitsNothing(): void
    {
        $this->seatEnabledFactor($this->userId);

        $this->signIn(self::PASSWORD);

        $this->assertStatus(Response::HTTP_UNAUTHORIZED);
        $this->assertStringContainsString('second-factor-required', $this->content());
        $this->assertSame(0, $this->activeSessions(), 'no session row is minted without the code');
        $this->assertSame(0, $this->failedCodeAttemptsOf($this->userId), 'a missing code is not a refusal');
        $this->assertSame(0, $this->failedPasswordAttempts(), 'the correct password counts no failure');

        // The cookie the refusal carried authenticates nothing.
        $this->client->request(Request::METHOD_GET, '/api/v1/me');
        $this->assertStatus(Response::HTTP_UNAUTHORIZED);
    }

    public function testAnAcceptedCodeSignsTheDeviceIn(): void
    {
        $this->seatEnabledFactor($this->userId);

        $this->signIn(self::PASSWORD, $this->currentFactorCode());

        $this->assertStatus(Response::HTTP_NO_CONTENT);
        $this->assertSame(1, $this->activeSessions());
        $this->assertSame(0, $this->failedCodeAttemptsOf($this->userId));
    }

    public function testARefusedCodeAnswersExactlyWhatAWrongPasswordAnswersAndIsCounted(): void
    {
        $this->seatEnabledFactor($this->userId);

        $this->signIn('not-the-password');
        $this->assertStatus(Response::HTTP_UNAUTHORIZED);
        [$wrongPassword, $wrongPasswordMembers] = $this->comparableRefusal($this->content(), 'a wrong password');

        $this->signIn(self::PASSWORD, $this->wrongFactorCode());
        $this->assertStatus(Response::HTTP_UNAUTHORIZED);
        [$wrongCode, $wrongCodeMembers] = $this->comparableRefusal($this->content(), 'a wrong code');

        $this->assertRefusalsAreIndistinguishable(
            ['a wrong password' => $wrongPassword, 'a wrong code' => $wrongCode],
            [$wrongPasswordMembers, $wrongCodeMembers],
        );
        $this->assertSame(1, $this->failedCodeAttemptsOf($this->userId));
        $this->assertSame(1, $this->auditRowsOf($this->userId, 'SECOND_FACTOR_CODE_REFUSED'));
        $this->assertSame(0, $this->activeSessions());
    }

    public function testTheTenthRefusalLocksTheSecondStepAndTheRightCodeIsThenRefused(): void
    {
        $this->seatEnabledFactor($this->userId);
        $this->service(Connection::class)->executeStatement(
            'UPDATE identity_totp_factor SET failed_code_attempts = :count WHERE user_id = CAST(:id AS uuid)',
            ['count' => TotpFactor::MAX_FAILED_CODES - 1, 'id' => $this->userId],
        );

        $this->signIn(self::PASSWORD, $this->wrongFactorCode());

        $this->assertStatus(Response::HTTP_UNAUTHORIZED);
        $this->assertTrue($this->secondStepIsLocked($this->userId));
        $this->assertSame(1, $this->auditRowsOf($this->userId, 'SECOND_FACTOR_LOCKED'));

        $this->signIn(self::PASSWORD, $this->currentFactorCode());

        $this->assertStatus(Response::HTTP_UNAUTHORIZED);
        $this->assertStringNotContainsString('second-factor-required', $this->content());
        $this->assertSame(TotpFactor::MAX_FAILED_CODES + 1, $this->failedCodeAttemptsOf($this->userId));
        $this->assertSame(0, $this->activeSessions());
    }

    public function testAnIdentityWithoutAFactorIgnoresACodeItWasNeverAskedFor(): void
    {
        $this->signIn(self::PASSWORD, '000000');

        $this->assertStatus(Response::HTTP_NO_CONTENT);
        $this->assertSame(1, $this->activeSessions());
    }

    private function signIn(string $password, ?string $code = null): void
    {
        $body = ['email' => $this->email, 'password' => $password];

        if (null !== $code) {
            $body['code'] = $code;
        }

        $this->client->getCookieJar()->clear();
        $this->client->request(
            Request::METHOD_POST,
            self::LOGIN_PATH,
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_ORIGIN' => 'http://localhost',
            ],
            content: \json_encode($body, JSON_THROW_ON_ERROR),
        );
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

    private function activeSessions(): int
    {
        $count = $this->service(Connection::class)->fetchOne(
            "SELECT count(*) FROM iam_session WHERE user_id = CAST(:id AS uuid) AND status = 'ACTIVE'",
            ['id' => $this->userId],
        );
        $this->assertIsNumeric($count);

        return (int) $count;
    }

    private function failedPasswordAttempts(): int
    {
        $count = $this->service(Connection::class)->fetchOne(
            'SELECT failed_attempts FROM identity_user WHERE id = CAST(:id AS uuid)',
            ['id' => $this->userId],
        );
        $this->assertIsNumeric($count);

        return (int) $count;
    }
}
