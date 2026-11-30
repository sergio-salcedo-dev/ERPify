<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use DateInterval;
use Doctrine\DBAL\Connection;
use Erpify\Iam\Identity\Application\ResetSecondFactor;
use Erpify\Iam\Identity\Application\TotpSecretVault;
use Erpify\Iam\Identity\Infrastructure\Controller\UserResetSecondFactorController;
use Erpify\Iam\Identity\Infrastructure\Http\UserResourceMapper;
use Erpify\Iam\Session\Domain\Entity\Session;
use Erpify\Iam\Session\Domain\Repository\SessionRepository;
use Erpify\Iam\Session\Domain\SessionId;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Audit\Application\SubjectErasureReconciler;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\AuthenticatesFunctionalRequests;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeedsAnOrganizationMember;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mime\Email;

/**
 * Resetting another identity's second factor through the real route: the caller's own password, and the caller's own
 * code when the caller holds a factor, before anything about the target is read; then the target's factor row, its
 * recovery codes and its key go in one transaction with every session of the target, the key labelled
 * `credential-retired` so the subject-erasure reconciler leaves it out; the owner is mailed, and every other active
 * administrator too when the target holds `ADMIN`. Afterwards the target signs in with the password alone.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the route, the factor row, the keystore, the sessions, the mailer
 *                                                   and the reconciler the reset answers to
 */
#[CoversClass(UserResetSecondFactorController::class)]
#[CoversClass(ResetSecondFactor::class)]
#[CoversClass(UserResourceMapper::class)]
final class SecondFactorResetFunctionalTest extends WebTestCase
{
    use AuthenticatesFunctionalRequests;
    use ResolvesContainerServices;
    use SeatsAnEnabledSecondFactor;
    use SeedsAnOrganizationMember;

    /** The password `authenticateAs()` gives the administrator it seats. */
    private const string ADMIN_PASSWORD = 'functional-password';

    private const string TARGET_PASSWORD = 'the-password-of-a-reset-member';

    private const string RESET_SUBJECT = 'Two-step verification was reset on your ERPify account';

    private const string ALERT_SUBJECT = 'Two-step verification reset on an ERPify administrator account';

    private KernelBrowser $client;

    private string $adminId = '';

    private string $adminEmail = '';

    private string $targetId = '';

    private string $targetEmail = '';

    #[Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();

        $this->targetId = Uuid::generate();
        $this->targetEmail = \sprintf('two-step-reset-%s@erpify.test', \str_replace('-', '', $this->targetId));
        $this->seedAnOrganizationMember($this->targetId, $this->targetEmail, self::TARGET_PASSWORD);

        $this->adminEmail = \sprintf('two-step-resetter-%s@erpify.test', \str_replace('-', '', Uuid::generate()));
        $this->authenticateAs($this->client, $this->adminEmail, [Role::ADMIN->value]);
        $this->adminId = $this->identityIdOf($this->adminEmail);
    }

    protected function tearDown(): void
    {
        $connection = $this->service(Connection::class);

        foreach ([$this->targetId, $this->adminId] as $id) {
            $connection->executeStatement('DELETE FROM iam_session WHERE user_id = CAST(:id AS uuid)', ['id' => $id]);
            $connection->executeStatement(
                'DELETE FROM audit_log WHERE resource_id = CAST(:id AS uuid) OR actor_id = CAST(:id AS uuid)',
                ['id' => $id],
            );
            $connection->executeStatement(
                'DELETE FROM event_store WHERE aggregate_id = CAST(:id AS uuid)',
                ['id' => $id],
            );
            $this->forgetFactorOf($id);
        }

        $this->forgetTheOrganizationMember($this->targetId, $this->targetEmail);
        $connection->executeStatement(
            'DELETE FROM identity_user WHERE id = CAST(:id AS uuid)',
            ['id' => $this->adminId],
        );

        parent::tearDown();
    }

    public function testAnotherAdministratorResetsTheFactorEndsTheTargetsSessionsAndRetiresItsKey(): void
    {
        $this->seatEnabledFactor($this->targetId);
        $this->seatSessionOf($this->targetId);
        $scope = TotpSecretVault::scopeOf($this->scopeIdOf($this->targetId))->toString();
        $this->assertTrue($this->detailSaysASecondFactorIsEnabled(), 'the detail offers the reset where it applies');

        $this->reset($this->targetId, self::ADMIN_PASSWORD);

        $this->assertStatus(Response::HTTP_NO_CONTENT);
        $this->assertSame(0, $this->factorRowsOf($this->targetId), 'the factor row, its codes with it, is deleted');
        $this->assertSame('credential-retired', $this->destroyReasonOf($scope), 'its key is destroyed with it');
        $this->assertSame(0, $this->activeSessionsOf($this->targetId), 'every session of the target is ended');
        $this->assertSame(1, $this->resetRowsActedBy($this->adminId));
        $this->assertNotContains(
            $scope,
            $this->service(SubjectErasureReconciler::class)->unreconciledScopes(),
            'a reset erased nobody, so its tombstone owes the reconciler no evidence',
        );

        $notice = $this->mailTo($this->targetEmail, self::RESET_SUBJECT);
        $this->assertStringContainsString('every session signed in to the account was ended', $notice);
        $this->assertCount(0, $this->mailsTitled(self::ALERT_SUBJECT), 'the target holds no ADMIN: nobody is alerted');

        $this->assertFalse($this->detailSaysASecondFactorIsEnabled());
    }

    public function testTheTargetThenSignsInWithThePasswordAlone(): void
    {
        $this->seatEnabledFactor($this->targetId);

        $this->reset($this->targetId, self::ADMIN_PASSWORD);
        $this->assertStatus(Response::HTTP_NO_CONTENT);

        $this->client->getCookieJar()->clear();
        $this->client->request(
            Request::METHOD_POST,
            '/api/v1/backoffice/login',
            server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_ORIGIN' => 'http://localhost',
            ],
            content: \json_encode(
                ['email' => $this->targetEmail, 'password' => self::TARGET_PASSWORD],
                JSON_THROW_ON_ERROR,
            ),
        );

        $this->assertStatus(Response::HTTP_NO_CONTENT);
        $this->assertSame(1, $this->activeSessionsOf($this->targetId));
    }

    /**
     * The reset is the one lift of the hard lock besides a recovery code, and the owner is told of the lock it lifted.
     */
    public function testALockedFactorIsResetAndTheLockIsTold(): void
    {
        $this->seatEnabledFactor($this->targetId);
        $this->lockSecondStepOf($this->targetId);

        $this->reset($this->targetId, self::ADMIN_PASSWORD);

        $this->assertStatus(Response::HTTP_NO_CONTENT);
        $this->assertSame(0, $this->factorRowsOf($this->targetId));
        $this->assertStringContainsString('locked', $this->mailTo($this->targetEmail, self::RESET_SUBJECT));
    }

    /**
     * For an administrator account every other active administrator is alerted, the caller included; the target is
     * told as the owner, never alerted as an administrator, and no alert names the account.
     */
    public function testAnAdministratorTargetAlertsTheOtherActiveAdministratorsTheCallerIncluded(): void
    {
        $this->service(Connection::class)->executeStatement(
            'UPDATE identity_user SET roles = \'["ADMIN"]\' WHERE id = CAST(:id AS uuid)',
            ['id' => $this->targetId],
        );
        $this->seatEnabledFactor($this->targetId);

        $this->reset($this->targetId, self::ADMIN_PASSWORD);

        $this->assertStatus(Response::HTTP_NO_CONTENT);
        $alert = $this->mailTo($this->adminEmail, self::ALERT_SUBJECT);
        $this->assertStringNotContainsString($this->targetEmail, $alert);
        $this->mailTo($this->targetEmail, self::RESET_SUBJECT);
        $this->assertSame(
            [],
            \array_filter(
                $this->mailsTitled(self::ALERT_SUBJECT),
                fn (Email $message): bool => $this->targetEmail === ($message->getTo()[0] ?? null)?->getAddress(),
            ),
        );
    }

    /**
     * The caller's own factor is part of the proof: its password alone is refused, and the target is untouched.
     */
    public function testACallerHoldingAFactorMustProveItsCode(): void
    {
        $this->seatEnabledFactor($this->adminId);
        $this->seatEnabledFactor($this->targetId);

        $this->reset($this->targetId, self::ADMIN_PASSWORD);

        $this->assertStatus(Response::HTTP_FORBIDDEN);
        $this->assertStringContainsString('invalid-second-factor-code', $this->content());
        $this->assertSame(1, $this->factorRowsOf($this->targetId));

        $this->reset($this->targetId, self::ADMIN_PASSWORD, $this->currentFactorCode());

        $this->assertStatus(Response::HTTP_NO_CONTENT);
        $this->assertSame(0, $this->factorRowsOf($this->targetId));
    }

    /**
     * Refused even with the caller's password and own code: aimed at oneself the reset would be the disable without a
     * code of the factor it removes.
     */
    public function testASelfResetIsRefusedAndRemovesNothing(): void
    {
        $this->seatEnabledFactor($this->adminId);

        $this->reset($this->adminId, self::ADMIN_PASSWORD, $this->currentFactorCode());

        $this->assertStatus(Response::HTTP_CONFLICT);
        $this->assertStringContainsString('self-second-factor-reset-forbidden', $this->content());
        $this->assertSame(1, $this->factorRowsOf($this->adminId));
        $this->assertSame(0, $this->resetRowsActedBy($this->adminId));
    }

    public function testAWrongCallerPasswordIsRefusedBeforeTheTargetIsRead(): void
    {
        $this->seatEnabledFactor($this->targetId);

        foreach ([$this->targetId, $this->adminId, 'not-a-uuid', Uuid::generate()] as $target) {
            $this->reset($target, 'not-the-password');

            $this->assertStatus(Response::HTTP_FORBIDDEN);
            $this->assertStringContainsString('invalid-current-password', $this->content());
        }

        $this->assertSame(1, $this->factorRowsOf($this->targetId));
    }

    public function testAProvenCallerIsToldOfAnAbsentFactorAnAbsentIdentityAndAMalformedId(): void
    {
        $this->reset($this->targetId, self::ADMIN_PASSWORD);
        $this->assertStatus(Response::HTTP_CONFLICT);
        $this->assertStringContainsString('second-factor-not-enrolled', $this->content());

        $this->reset(Uuid::generate(), self::ADMIN_PASSWORD);
        $this->assertStatus(Response::HTTP_NOT_FOUND);
        $this->assertStringContainsString('user-not-found', $this->content());

        $this->reset('not-a-uuid', self::ADMIN_PASSWORD);
        $this->assertStatus(Response::HTTP_BAD_REQUEST);
        $this->assertStringContainsString('invalid-uuid', $this->content());
    }

    public function testAnIdentityWithoutThePermissionIsRefused(): void
    {
        $this->seatEnabledFactor($this->targetId);
        $this->authenticateClient($this->client);

        $this->reset($this->targetId, self::ADMIN_PASSWORD);

        $this->assertStatus(Response::HTTP_FORBIDDEN);
        $this->assertStringContainsString('forbidden', $this->content());
        $this->assertSame(1, $this->factorRowsOf($this->targetId));
    }

    private function reset(string $targetId, string $password, ?string $code = null): void
    {
        $body = ['currentPassword' => $password];

        if (null !== $code) {
            $body['code'] = $code;
        }

        $this->client->request(
            Request::METHOD_POST,
            \sprintf('/api/v1/backoffice/users/%s/second-factor/reset', $targetId),
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            content: \json_encode($body, JSON_THROW_ON_ERROR),
        );
    }

    private function detailSaysASecondFactorIsEnabled(): bool
    {
        $this->client->request(
            Request::METHOD_GET,
            \sprintf('/api/v1/backoffice/users/%s', $this->targetId),
            server: ['HTTP_ACCEPT' => 'application/json'],
        );
        $this->assertStatus(Response::HTTP_OK);

        $decoded = \json_decode($this->content(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);
        $resource = $decoded['data'] ?? null;
        $this->assertIsArray($resource);
        $enabled = $resource['secondFactorEnabled'] ?? null;
        $this->assertIsBool($enabled);

        return $enabled;
    }

    private function seatSessionOf(string $userId): void
    {
        $session = Session::start(
            SessionId::generate()->toString(),
            $userId,
            self::FUNCTIONAL_ORGANIZATION_ID,
            'Reset target device',
            '127.0.0.1',
            $this->service(Clock::class)->now()->add(new DateInterval('P1D')),
        );
        $session->pullDomainEvents();
        $this->service(SessionRepository::class)->save($session);
        $this->assertSame(1, $this->activeSessionsOf($userId));
    }

    /**
     * The text of the one mail sent to `$recipient` under `$subject`.
     */
    private function mailTo(string $recipient, string $subject): string
    {
        $found = \array_values(\array_filter(
            $this->mailsTitled($subject),
            static fn (Email $message): bool => $recipient === ($message->getTo()[0] ?? null)?->getAddress(),
        ));
        $this->assertCount(1, $found, $subject . ' to ' . $recipient);
        $message = $found[0] ?? null;
        $this->assertInstanceOf(Email::class, $message);

        return (string) $message->getTextBody();
    }

    /**
     * @return list<Email>
     */
    private function mailsTitled(string $subject): array
    {
        return \array_values(\array_filter(
            self::getMailerMessages(),
            static fn (object $message): bool => $message instanceof Email && $subject === $message->getSubject(),
        ));
    }

    private function resetRowsActedBy(string $actorId): int
    {
        $count = $this->service(Connection::class)->fetchOne(
            "SELECT count(*) FROM audit_log WHERE action = 'SECOND_FACTOR_RESET' AND actor_id = CAST(:id AS uuid)",
            ['id' => $actorId],
        );
        $this->assertIsNumeric($count);

        return (int) $count;
    }

    private function activeSessionsOf(string $userId): int
    {
        $count = $this->service(Connection::class)->fetchOne(
            "SELECT count(*) FROM iam_session WHERE user_id = CAST(:id AS uuid) AND status = 'ACTIVE'",
            ['id' => $userId],
        );
        $this->assertIsNumeric($count);

        return (int) $count;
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

    private function factorRowsOf(string $userId): int
    {
        $count = $this->service(Connection::class)->fetchOne(
            'SELECT count(*) FROM identity_totp_factor WHERE user_id = CAST(:id AS uuid)',
            ['id' => $userId],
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
