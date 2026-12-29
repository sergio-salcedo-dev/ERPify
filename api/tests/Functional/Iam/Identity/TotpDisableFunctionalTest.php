<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Doctrine\DBAL\Connection;
use Erpify\Iam\Identity\Application\DisableTotpFactor;
use Erpify\Iam\Identity\Application\TotpSecretVault;
use Erpify\Iam\Identity\Domain\Entity\TotpFactor;
use Erpify\Iam\Identity\Infrastructure\Controller\DisableTotpFactorController;
use Erpify\Iam\Identity\Infrastructure\Http\DisableTotpFactorRequest;
use Erpify\Iam\Identity\Infrastructure\Security\SecondFactorDisableThrottle;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Audit\Application\SubjectErasureReconciler;
use Erpify\Shared\Audit\Infrastructure\Persistence\DbalSubjectErasureReconciler;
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
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Disabling the second factor through the real route: the password first and only then an app or recovery code of
 * the factor (owner, Dc, 2026-11-29); a refused code spends the factor's one persisted count, the one the sign-in
 * spends, so a locked factor refuses an app code here too and takes a recovery code; and a disable deletes the row
 * and destroys its key in one transaction, labelling the tombstone `credential-retired`, which the subject-erasure
 * reconciler leaves out because nobody was erased. Afterwards the identity re-proves with its password alone and
 * may enrol again.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the route, its budget, the factor row, the keystore and the
 *                                                   reconciler the disable answers to
 */
#[CoversClass(DisableTotpFactorController::class)]
#[CoversClass(DisableTotpFactorRequest::class)]
#[CoversClass(DisableTotpFactor::class)]
#[CoversClass(SecondFactorDisableThrottle::class)]
#[CoversClass(DbalSubjectErasureReconciler::class)]
final class TotpDisableFunctionalTest extends WebTestCase
{
    use AuthenticatesFunctionalRequests;
    use ResolvesContainerServices;
    use SeatsAnEnabledSecondFactor;
    use SeedsAnOrganizationMember;

    private const string DISABLE_ENDPOINT = '/api/v1/me/second-factor/totp/disable';

    private const string SESSION_PASSWORD = 'functional-password';

    private KernelBrowser $client;

    private string $userId = '';

    private string $email = '';

    #[Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();

        $this->email = \sprintf('two-step-disable-%s@erpify.test', \str_replace('-', '', Uuid::generate()));
        $this->authenticateAs($this->client, $this->email, [Role::VIEWER->value]);
        $this->userId = $this->identityIdOf($this->email);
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

    public function testThePasswordThenAnAppCodeDisableTheFactorAndRetireItsKey(): void
    {
        $this->seatEnabledFactor($this->userId);
        $scope = TotpSecretVault::scopeOf($this->scopeIdOf($this->userId))->toString();

        $this->disable(self::SESSION_PASSWORD, $this->currentFactorCode());

        $this->assertStatus(Response::HTTP_NO_CONTENT);
        $this->assertSame(0, $this->factorRows(), 'the factor row, its codes with it, is deleted');
        $this->assertSame('credential-retired', $this->destroyReasonOf($scope), 'its key is destroyed with it');
        $this->assertSame(1, $this->auditRowsOf($this->userId, 'SECOND_FACTOR_DISABLED'));
        $this->assertNotContains(
            $scope,
            $this->service(SubjectErasureReconciler::class)->unreconciledScopes(),
            'a disable erased nobody, so its tombstone owes the reconciler no evidence',
        );

        // The identity is back to its password alone: an enrolment needs no code any more.
        $this->sessionPost('/api/v1/me/second-factor/totp', ['currentPassword' => self::SESSION_PASSWORD]);
        $this->assertStatus(Response::HTTP_CREATED);
    }

    /**
     * The password is checked before the code: a wrong password is refused without the code being evaluated, so it
     * spends neither the code budget nor the factor's count.
     */
    public function testAWrongPasswordIsRefusedBeforeTheCodeIsEvaluated(): void
    {
        $this->seatEnabledFactor($this->userId);

        $this->disable('not-the-password', $this->wrongFactorCode());

        $this->assertStatus(Response::HTTP_FORBIDDEN);
        $this->assertStringContainsString('invalid-current-password', $this->content());
        $this->assertSame(0, $this->failedCodeAttemptsOf($this->userId), 'the code was never evaluated');
        $this->assertSame(1, $this->factorRows());
    }

    public function testAMissingOrRefusedCodeIsRefusedAndOnlyTheRefusalIsCounted(): void
    {
        $this->seatEnabledFactor($this->userId);

        $this->disable(self::SESSION_PASSWORD, null);

        $this->assertStatus(Response::HTTP_FORBIDDEN);
        $this->assertStringContainsString('invalid-second-factor-code', $this->content());
        $this->assertSame(0, $this->failedCodeAttemptsOf($this->userId), 'a missing code is not a refusal');

        $this->disable(self::SESSION_PASSWORD, $this->wrongFactorCode());

        $this->assertStatus(Response::HTTP_FORBIDDEN);
        $this->assertStringContainsString('invalid-second-factor-code', $this->content());
        $this->assertSame(1, $this->failedCodeAttemptsOf($this->userId), 'the sign-in count is spent here too');
        $this->assertSame(1, $this->factorRows());
    }

    public function testALockedFactorRefusesAnAppCodeAndARecoveryCodeDisablesIt(): void
    {
        $this->seatEnabledFactor($this->userId);
        $codes = $this->seatRecoveryCodes($this->userId);
        $this->lockSecondStepOf($this->userId);

        $this->disable(self::SESSION_PASSWORD, $this->currentFactorCode());

        $this->assertStatus(Response::HTTP_FORBIDDEN);
        $this->assertStringContainsString('invalid-second-factor-code', $this->content());
        $this->assertSame(1, $this->factorRows(), 'a locked factor refuses even the right app code');
        $this->assertSame(TotpFactor::MAX_FAILED_CODES + 1, $this->failedCodeAttemptsOf($this->userId));

        $this->disable(self::SESSION_PASSWORD, $codes[0] ?? '');

        $this->assertStatus(Response::HTTP_NO_CONTENT);
        $this->assertSame(0, $this->factorRows());
        $this->assertSame(1, $this->auditRowsOf($this->userId, 'SECOND_FACTOR_RECOVERY_CODE_USED'));

        // The row and what it still owed are gone; the owner is told both, in the one notice of the disable.
        $notice = $this->mailTitled('Two-step verification was turned off on your ERPify account');
        $this->assertStringContainsString('one recovery code', $notice);
        // The recovery code lifted the lock on its way before anyone was told of it: the lock is the fact told, and
        // it stands for the refusals the code cleared, which are its own.
        $this->assertStringContainsString('had locked after repeated wrong verification codes', $notice);
        $this->assertStringNotContainsString('several wrong verification codes', $notice);
        $this->assertDoesNotMatchRegularExpression('/[0-9A-Z]{4}-[0-9A-Z]{4}-[0-9A-Z]{4}/', $notice);
    }

    public function testTheRoutesOwnBudgetRefusesBeforeAnythingIsEvaluated(): void
    {
        $this->seatEnabledFactor($this->userId);
        // In the test environment a bucket does not survive from one request to the next, so it is spent from the
        // container just before the request that meets it.
        $factory = self::getContainer()->get('limiter.second_factor_disable_per_identity');
        $this->assertInstanceOf(RateLimiterFactoryInterface::class, $factory);
        $this->assertTrue($factory->create($this->userId)->consume(10)->isAccepted(), 'the whole window is spent');

        $this->disable(self::SESSION_PASSWORD, $this->wrongFactorCode());

        $this->assertStatus(Response::HTTP_TOO_MANY_REQUESTS);
        $this->assertSame(0, $this->failedCodeAttemptsOf($this->userId));
        $this->assertSame(1, $this->factorRows());
    }

    public function testAProvenPasswordWithoutAnEnabledFactorIsToldThereIsNone(): void
    {
        $this->disable(self::SESSION_PASSWORD, '123456');

        $this->assertStatus(Response::HTTP_CONFLICT);
        $this->assertStringContainsString('second-factor-not-enrolled', $this->content());
    }

    /**
     * The text of the one mail the last request sent this test's identity under `$subject`.
     */
    private function mailTitled(string $subject): string
    {
        $found = \array_values(\array_filter(
            self::getMailerMessages(),
            fn (object $message): bool => $message instanceof Email
                && $subject === $message->getSubject()
                && $this->email === ($message->getTo()[0] ?? null)?->getAddress(),
        ));
        $this->assertCount(1, $found, $subject);
        $message = \array_shift($found);

        return (string) $message->getTextBody();
    }

    private function disable(string $password, ?string $code): void
    {
        $body = ['currentPassword' => $password];

        if (null !== $code) {
            $body['code'] = $code;
        }

        $this->sessionPost(self::DISABLE_ENDPOINT, $body);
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

    private function scopeIdOf(string $userId): string
    {
        $scope = $this->service(Connection::class)->fetchOne(
            'SELECT scope_id FROM identity_totp_factor WHERE user_id = CAST(:id AS uuid)',
            ['id' => $userId],
        );
        $this->assertIsString($scope);

        return $scope;
    }

    private function destroyReasonOf(string $scope): ?string
    {
        $reason = $this->service(Connection::class)->fetchOne(
            'SELECT destroy_reason FROM dek_keystore WHERE encryption_scope_id = :scope AND destroyed_at IS NOT NULL',
            ['scope' => $scope],
        );

        return \is_string($reason) ? $reason : null;
    }

    private function factorRows(): int
    {
        $count = $this->service(Connection::class)->fetchOne(
            'SELECT count(*) FROM identity_totp_factor WHERE user_id = CAST(:id AS uuid)',
            ['id' => $this->userId],
        );
        $this->assertIsNumeric($count);

        return (int) $count;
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
