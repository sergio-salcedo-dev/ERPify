<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Application\AccountActPolicy;
use Erpify\Iam\Identity\Application\AdministeredOrganizations;
use Erpify\Iam\Identity\Application\ChangeUserStatus;
use Erpify\Iam\Identity\Domain\Exception\LastActiveAdministratorProtected;
use Erpify\Iam\Identity\Infrastructure\Http\RefusedAccountActAuditListener;
use Erpify\Iam\Session\Domain\Entity\Session;
use Erpify\Iam\Session\Domain\Repository\SessionRepository;
use Erpify\Iam\Session\Infrastructure\Persistence\Doctrine\DbalOrganizationSessions;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\AuthenticatesFunctionalRequests;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * What the administrator of one organization, and the operator, may do to somebody who belongs to two: a viewer of the
 * first and the only administrator of the second, signed in to both.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(AccountActPolicy::class)]
#[CoversClass(AdministeredOrganizations::class)]
#[CoversClass(DbalOrganizationSessions::class)]
#[CoversClass(RefusedAccountActAuditListener::class)]
final class PersonOfTwoOrganizationsFunctionalTest extends WebTestCase
{
    use AuthenticatesFunctionalRequests;
    use ResolvesContainerServices;

    private const string FIRST = FixedTenantContext::ORGANIZATION_ID;

    private const string SECOND = FixedTenantContext::OTHER_ORGANIZATION_ID;

    private KernelBrowser $client;

    private Connection $connection;

    private string $person;

    #[Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->connection = $this->service(EntityManagerInterface::class)->getConnection();
        $this->empty();
        $this->authenticateAdminClient($this->client);

        $this->person = Uuid::generate();
        $this->connection->executeStatement(
            'INSERT INTO identity_user (id, email, password_hash, status, failed_attempts, created_at, updated_at) '
            . "VALUES (CAST(:id AS uuid), :email, NULL, 'ACTIVE', 0, NOW(), NOW())",
            ['id' => $this->person, 'email' => $this->person . '@erpify.test'],
        );
        $this->seatMember($this->person, self::FIRST, [Role::VIEWER->value]);
        $this->seatMember($this->person, self::SECOND, [Role::ADMIN->value]);

        foreach ([self::FIRST, self::SECOND] as $organizationId) {
            $this->service(SessionRepository::class)->save(Session::start(
                Uuid::generate(),
                $this->person,
                $organizationId,
                'A browser',
                '127.0.0.1',
                $this->service(Clock::class)->now()->modify('+1 day'),
            ));
        }
    }

    protected function tearDown(): void
    {
        $this->empty();
        parent::tearDown();
    }

    #[Test]
    public function suspendingThemHereEndsTheirSessionsHereAndNothingElsewhere(): void
    {
        $this->changeStatusTo('SUSPENDED');

        self::assertResponseIsSuccessful();
        $this->assertSame([self::SECOND], $this->column(
            "SELECT organization_id FROM iam_session WHERE status = 'ACTIVE' AND user_id = CAST(? AS uuid)",
        ));
        $this->assertSame(['ACTIVE'], $this->column('SELECT status FROM identity_user WHERE id = CAST(? AS uuid)'));
        $this->assertSame([self::SECOND], $this->column(
            "SELECT organization_id FROM membership WHERE status = 'ACTIVE' AND user_id = CAST(? AS uuid)",
        ));
    }

    /** The trail of the organization that tried keeps that it tried and not on whom. */
    #[Test]
    #[DataProvider('provideAnActOnTheirWholeAccountIsRefusedAndRecordedCases')]
    public function anActOnTheirWholeAccountIsRefusedAndRecorded(string $method, string $path, string $status): void
    {
        $this->connection->executeStatement(
            "UPDATE identity_user SET failed_attempts = 10, locked_until = TIMESTAMP '2100-01-01' "
            . 'WHERE id = CAST(? AS uuid)',
            [$this->person],
        );

        $this->send($method, \sprintf($path, $this->person), \array_filter(['status' => $status]));

        self::assertResponseStatusCodeSame(409);
        $this->assertStringContainsString(
            '"account-not-manageable"',
            (string) $this->client->getResponse()->getContent(),
        );
        $this->assertSame(['ACTIVE'], $this->column('SELECT status FROM identity_user WHERE id = CAST(? AS uuid)'));
        /** @var list<array{organization_id: mixed, resource_type: mixed, resource_id: mixed, metadata: mixed}> $rows */
        $rows = $this->owner()->fetchAllAssociative(
            'SELECT organization_id, resource_type, resource_id, metadata FROM audit_log '
            . "WHERE action = 'ACCOUNT_ACT_REFUSED'",
        );
        $this->assertCount(1, $rows);
        $this->assertSame(
            [self::FIRST, null, null],
            [$rows[0]['organization_id'], $rows[0]['resource_type'], $rows[0]['resource_id']],
        );
        $this->assertIsString($rows[0]['metadata']);
        $this->assertStringContainsString('account-not-manageable', $rows[0]['metadata']);
        $this->assertStringNotContainsString($this->person, $rows[0]['metadata']);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function provideAnActOnTheirWholeAccountIsRefusedAndRecordedCases(): iterable
    {
        $user = '/api/v1/backoffice/users/%s';

        yield 'deactivate' => [Request::METHOD_PATCH, $user . '/status', 'DEACTIVATED'];
        yield 'unlock' => [Request::METHOD_POST, $user . '/unlock', ''];
        yield 'erase' => [Request::METHOD_POST, $user . '/erase', ''];
        yield 'reset the second factor' => [Request::METHOD_POST, $user . '/second-factor/reset', ''];
    }

    #[Test]
    public function theOperatorIsToldWhichOrganizationWouldBeLeftWithNoAdministrator(): void
    {
        try {
            $this->service(ChangeUserStatus::class)->deactivate($this->person);
            $this->fail('An organization was left with nobody to administer it.');
        } catch (LastActiveAdministratorProtected $refusal) {
            $this->assertSame([self::SECOND], $refusal->organizationIds());
        }

        $this->assertSame(['ACTIVE'], $this->column('SELECT status FROM identity_user WHERE id = CAST(? AS uuid)'));
        $another = Uuid::generate();
        $this->connection->executeStatement(
            'INSERT INTO identity_user (id, email, password_hash, status, failed_attempts, created_at, updated_at) '
            . "VALUES (CAST(:id AS uuid), :email, NULL, 'ACTIVE', 0, NOW(), NOW())",
            ['id' => $another, 'email' => $another . '@erpify.test'],
        );
        $this->seatMember($another, self::SECOND, [Role::ADMIN->value]);

        $this->service(ChangeUserStatus::class)->deactivate($this->person);

        $this->assertSame(
            ['DEACTIVATED'],
            $this->column('SELECT status FROM identity_user WHERE id = CAST(? AS uuid)'),
        );
        $this->assertSame([], $this->column(
            "SELECT organization_id FROM iam_session WHERE status = 'ACTIVE' AND user_id = CAST(? AS uuid)",
        ));
        $this->assertSame([null], $this->column(
            "SELECT organization_id FROM audit_log WHERE action = 'USER_DEACTIVATED' AND resource_id = ?",
        ), 'neither organization reads in its trail what the operator did for the installation');
    }

    private function changeStatusTo(string $status): void
    {
        $this->send(
            Request::METHOD_PATCH,
            \sprintf('/api/v1/backoffice/users/%s/status', $this->person),
            ['status' => $status],
        );
    }

    /**
     * @param array<string, string> $payload
     */
    private function send(string $method, string $path, array $payload): void
    {
        $this->client->request($method, $path, server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_ORIGIN' => 'http://localhost',
        ], content: \json_encode(
            \str_ends_with($path, '/unlock') ? null : ['currentPassword' => 'functional-password', ...$payload],
            JSON_THROW_ON_ERROR,
        ));
    }

    /**
     * @return list<mixed>
     */
    private function column(string $statement): array
    {
        return $this->owner()->fetchFirstColumn($statement, [$this->person]);
    }

    private function owner(): Connection
    {
        return OwnerConnection::beside($this->connection);
    }

    private function empty(): void
    {
        $this->owner()->executeStatement(
            'TRUNCATE iam_invitation, iam_session, membership, organization, identity_user, event_store, audit_log '
            . 'CASCADE',
        );
    }
}
