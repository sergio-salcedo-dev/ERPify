<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Doctrine\DBAL\Connection;
use Erpify\Iam\Identity\Domain\Entity\TotpFactor;
use Erpify\Iam\Identity\Infrastructure\Security\SecondFactorCodeThrottle;
use Erpify\Iam\Identity\Infrastructure\Security\SecondStepLoginGate;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\ComparesOpaqueRefusals;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeedsAnOrganizationMember;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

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
#[CoversClass(SecondFactorCodeThrottle::class)]
final class LoginSecondStepFunctionalTest extends WebTestCase
{
    use ComparesOpaqueRefusals;
    use ResolvesContainerServices;
    use SeatsAnEnabledSecondFactor;
    use SeedsAnOrganizationMember;

    private const string LOGIN_PATH = '/api/v1/backoffice/login';

    private const string PASSWORD = 'the-password-of-a-two-step-member';

    /** Both code buckets hold ten per window (`rate_limiter.yaml`). */
    private const int CODE_BUDGET = 10;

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

    public function testACorrectPasswordAloneAnswersSecondFactorRequiredAndAdmitsNothing(): void
    {
        $this->seatEnabledFactor($this->userId);

        $this->signIn(self::PASSWORD);

        $this->assertStatus(Response::HTTP_UNAUTHORIZED);
        $this->assertStringContainsString('second-factor-required', $this->content());
        $this->assertSame(0, $this->activeSessions(), 'no session row is minted without the code');
        $this->assertSame(0, $this->failedCodeAttemptsOf($this->userId), 'a missing code is not a refusal');
        $this->assertSame(0, $this->failedPasswordAttempts(), 'the correct password counts no failure');

        $this->assertStringNotContainsStringIgnoringCase(
            FixedTenantContext::ORGANIZATION_ID,
            $this->content() . $this->client->getResponse()->headers,
            'where they belong is told once they have proven who they are',
        );
        $this->assertStringNotContainsStringIgnoringCase('membership', $this->content());

        // The cookie the refusal carried authenticates nothing.
        $this->client->request(Request::METHOD_GET, '/api/v1/me');
        $this->assertStatus(Response::HTTP_UNAUTHORIZED);
        $this->assertStringNotContainsStringIgnoringCase('membership', $this->content());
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

    /**
     * The code of the step already accepted is its owner's code typed twice: refused like any refusal, recorded, and
     * counted toward neither the lock nor the cleared-failures notice.
     */
    public function testTheCodeOfTheStepAlreadyAcceptedIsRefusedRecordedAndNotCounted(): void
    {
        $this->seatEnabledFactor($this->userId);
        $code = $this->currentFactorCode();

        $this->signIn(self::PASSWORD, $code);
        $this->assertStatus(Response::HTTP_NO_CONTENT);

        $this->signIn(self::PASSWORD, $code);

        $this->assertStatus(Response::HTTP_UNAUTHORIZED);
        $this->assertStringNotContainsString('second-factor-required', $this->content());
        $this->assertSame(0, $this->failedCodeAttemptsOf($this->userId), 'a replay is not a guess');
        $this->assertSame(1, $this->auditRowsOf($this->userId, 'SECOND_FACTOR_CODE_REPLAYED'));
        $this->assertSame(0, $this->auditRowsOf($this->userId, 'SECOND_FACTOR_CODE_REFUSED'));
        $this->assertSame(1, $this->activeSessions(), 'only the first sign-in holds a session');
    }

    /**
     * Whether the second step is locked is not answered to a caller that presents no code: both ask for one alike.
     */
    public function testALockedAndAnUnlockedFactorAnswerAMissingCodeAlike(): void
    {
        $this->seatEnabledFactor($this->userId);

        $this->signIn(self::PASSWORD);
        $this->assertStatus(Response::HTTP_UNAUTHORIZED);
        [$unlocked, $unlockedMembers] = $this->comparableRefusal($this->content(), 'an unlocked factor');

        $this->service(Connection::class)->executeStatement(
            'UPDATE identity_totp_factor SET failed_code_attempts = :count, second_step_locked_at = now() '
            . 'WHERE user_id = CAST(:id AS uuid)',
            ['count' => TotpFactor::MAX_FAILED_CODES, 'id' => $this->userId],
        );

        $this->signIn(self::PASSWORD);
        $this->assertStatus(Response::HTTP_UNAUTHORIZED);
        [$locked, $lockedMembers] = $this->comparableRefusal($this->content(), 'a locked factor');

        $this->assertRefusalsAreIndistinguishable(
            ['an unlocked factor' => $unlocked, 'a locked factor' => $locked],
            [$unlockedMembers, $lockedMembers],
        );
        $this->assertSame(TotpFactor::MAX_FAILED_CODES, $this->failedCodeAttemptsOf($this->userId));
    }

    /**
     * A spent code budget refuses before the code is evaluated, so the refusal count on the row does not move.
     */
    public function testASpentCodeBudgetAnswers429AndLeavesTheCountAlone(): void
    {
        $this->seatEnabledFactor($this->userId);
        $this->drain('limiter.second_factor_code_per_identity');

        $this->signIn(self::PASSWORD, $this->wrongFactorCode());

        $this->assertStatus(Response::HTTP_TOO_MANY_REQUESTS);
        $this->assertSame(0, $this->failedCodeAttemptsOf($this->userId));
        $this->assertSame(0, $this->auditRowsOf($this->userId, 'SECOND_FACTOR_CODE_REFUSED'));
        $this->assertSame(0, $this->activeSessions());
    }

    /**
     * The enrolment's confirmation spends a budget of its own: a session that drained it cannot refuse the owner's
     * next sign-in, carrying the right code.
     */
    public function testADrainedConfirmationBudgetLeavesTheSignInBudgetWhole(): void
    {
        $this->seatEnabledFactor($this->userId);
        $this->drain('limiter.second_factor_confirm_per_identity');

        $this->signIn(self::PASSWORD, $this->currentFactorCode());

        $this->assertStatus(Response::HTTP_NO_CONTENT);
        $this->assertSame(1, $this->activeSessions());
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

    /**
     * Spends this identity's whole bucket in the named limiter from the container, before the one request that meets
     * it: in the test environment the bucket does not survive from one request to the next.
     */
    private function drain(string $limiter): void
    {
        $factory = self::getContainer()->get($limiter);
        $this->assertInstanceOf(RateLimiterFactoryInterface::class, $factory);
        $bucket = $factory->create($this->userId);

        $this->assertTrue($bucket->consume(self::CODE_BUDGET)->isAccepted(), 'the whole window is spent');
        $this->assertFalse($bucket->consume()->isAccepted());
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
        $count = OwnerConnection::beside($this->service(Connection::class))->fetchOne(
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
