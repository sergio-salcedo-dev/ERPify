<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use DateInterval;
use Doctrine\DBAL\Connection;
use Erpify\Iam\Identity\Application\TotpSecretVault;
use Erpify\Iam\Session\Domain\Entity\Session;
use Erpify\Iam\Session\Domain\Repository\SessionRepository;
use Erpify\Iam\Session\Domain\SessionId;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Support\Database\OwnerConnection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mime\Email;

/**
 * The scene the administrative second-factor reset is driven in, shared by the two functional classes that drive it:
 * a target seeded as an organization member, an administrator seated on the client, the request the back-office
 * sends, and the reads that say what the reset left behind. The using class also uses
 * {@see \Erpify\Tests\Functional\AuthenticatesFunctionalRequests},
 * {@see \Erpify\Tests\Functional\ResolvesContainerServices}, {@see SeatsAnEnabledSecondFactor} and
 * {@see \Erpify\Tests\Functional\SeedsAnOrganizationMember}, and calls {@see seatTheResetScene()} from `setUp()` and
 * {@see clearTheResetScene()} from `tearDown()`.
 */
trait DrivesTheAdministrativeReset
{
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

    /** @var list<string> the keystore scopes the seated factors created, removed with their rows in `tearDown` */
    private array $seatedScopes = [];

    private function seatTheResetScene(): void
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

    private function clearTheResetScene(): void
    {
        $connection = $this->service(Connection::class);

        foreach ([$this->targetId, $this->adminId] as $id) {
            OwnerConnection::beside($connection)->executeStatement(
                'DELETE FROM iam_session WHERE user_id = CAST(:id AS uuid)',
                ['id' => $id],
            );
            $connection->executeStatement(
                'DELETE FROM identity_owed_administrator_alert WHERE user_id = CAST(:id AS uuid)',
                ['id' => $id],
            );
            OwnerConnection::beside($connection)->executeStatement(
                'DELETE FROM audit_log WHERE resource_id = CAST(:id AS uuid) OR actor_id = CAST(:id AS uuid)',
                ['id' => $id],
            );
            OwnerConnection::beside($connection)->executeStatement(
                'DELETE FROM event_store WHERE aggregate_id = CAST(:id AS uuid)',
                ['id' => $id],
            );
            $this->forgetFactorOf($id);
        }

        // The seated keys, live or tombstoned by the reset: a test leaves no keystore row behind.
        foreach ($this->seatedScopes as $scope) {
            $connection->executeStatement(
                'DELETE FROM dek_keystore WHERE encryption_scope_id = :scope',
                ['scope' => $scope],
            );
        }

        $this->forgetTheOrganizationMember($this->targetId, $this->targetEmail);
        $connection->executeStatement(
            'DELETE FROM identity_user WHERE id = CAST(:id AS uuid)',
            ['id' => $this->adminId],
        );
    }

    /**
     * @SuppressWarnings("PHPMD.BooleanArgumentFlag") mirrors the request's own optional field
     */
    private function reset(
        string $targetId,
        string $password,
        ?string $code = null,
        bool $confirmLockedFactor = false,
    ): void {
        $body = ['currentPassword' => $password];

        if (null !== $code) {
            $body['code'] = $code;
        }

        if ($confirmLockedFactor) {
            $body['confirmLockedFactor'] = true;
        }

        $this->client->request(
            Request::METHOD_POST,
            \sprintf('/api/v1/backoffice/users/%s/second-factor/reset', $targetId),
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            content: \json_encode($body, JSON_THROW_ON_ERROR),
        );
    }

    private function seat(string $userId): void
    {
        $this->seatEnabledFactor($userId);
        $this->seatedScopes[] = TotpSecretVault::scopeOf($this->scopeIdOf($userId))->toString();
    }

    /**
     * @return array{bool, bool} what the back-office detail says of the target's factor: enabled, locked
     */
    private function secondFactorShownByTheDetail(): array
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
        $locked = $resource['secondFactorLocked'] ?? null;
        $this->assertIsBool($enabled);
        $this->assertIsBool($locked);

        return [$enabled, $locked];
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

        return (string) $found[0]->getTextBody();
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
        $count = OwnerConnection::beside($this->service(Connection::class))->fetchOne(
            "SELECT count(*) FROM audit_log WHERE action = 'SECOND_FACTOR_RESET' AND actor_id = CAST(:id AS uuid)",
            ['id' => $actorId],
        );
        $this->assertIsNumeric($count);

        return (int) $count;
    }

    private function selfRefusalRowsOf(string $actorId): int
    {
        $count = OwnerConnection::beside($this->service(Connection::class))->fetchOne(
            "SELECT count(*) FROM audit_log WHERE action = 'SELF_TARGETED_ACT_REFUSED' "
            . "AND actor_id = CAST(:id AS uuid) AND metadata->>'refusal' = 'self-second-factor-reset-forbidden'",
            ['id' => $actorId],
        );
        $this->assertIsNumeric($count);

        return (int) $count;
    }

    private function activeSessionsOf(string $userId): int
    {
        $count = OwnerConnection::beside($this->service(Connection::class))->fetchOne(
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
