<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Application\ChangeUserStatus;
use Erpify\Iam\Identity\Application\SwitchOrganization;
use Erpify\Iam\Session\Application\MoveSessionToOrganization;
use Erpify\Iam\Session\Application\RevokeAllSessions;
use Erpify\Iam\Session\Application\SessionSubjectLock;
use Erpify\Iam\Session\Domain\Repository\SessionRepository;
use Erpify\Iam\Session\Domain\SessionId;
use Erpify\Organization\Membership\Application\GrantMembership;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Event\Domain\EventBus;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Http\WhenAdmitted;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\AuthenticatesFunctionalRequests;
use Erpify\Tests\Functional\Iam\RunsARivalProcess;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Support\Database\OwnerConnection;
use Erpify\Tests\Unit\Iam\Session\Application\RecordingCurrentSessionReference;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Process\Process;

/**
 * A change of organization that meets, on another connection, whatever takes away the right to it.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(MoveSessionToOrganization::class)]
#[CoversClass(SwitchOrganization::class)]
final class SwitchOrganizationRaceFunctionalTest extends WebTestCase
{
    use AuthenticatesFunctionalRequests;
    use ResolvesContainerServices;
    use RunsARivalProcess;

    private const string FIRST = FixedTenantContext::ORGANIZATION_ID;

    private const string SECOND = FixedTenantContext::OTHER_ORGANIZATION_ID;

    private KernelBrowser $client;

    private Connection $connection;

    private string $userId;

    private string $sessionId;

    #[Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->connection = $this->service(EntityManagerInterface::class)->getConnection();
        $this->empty();

        $this->authenticateClient($this->client);
        $userId = $this->connection->fetchOne('SELECT id FROM identity_user');
        $this->assertIsString($userId);
        $this->userId = $userId;
        $this->assertIsString($this->seatedSessionId);
        $this->sessionId = $this->seatedSessionId;
        $this->seatMember($this->userId, self::SECOND, [Role::EDITOR->value]);
    }

    protected function tearDown(): void
    {
        $this->empty();
        parent::tearDown();
    }

    /**
     * @param Closure(self, string): void $first
     * @param list<string>                $activeAfterwards
     */
    #[Test]
    #[DataProvider('provideASwitchThatArrivesSecondOpensNothingCases')]
    public function aSwitchThatArrivesSecondOpensNothing(Closure $first, array $activeAfterwards): void
    {
        $this->enterOrganization(self::SECOND);

        $rival = $this->holding($first, 'switch', self::SECOND, $this->sessionId);

        $this->assertSame('membership-not-found', $this->outcomeOf($rival));
        $this->assertSame($activeAfterwards, $this->activeSessions());
    }

    /** @return iterable<string, array{Closure(self, string): void, list<string>}> */
    public static function provideASwitchThatArrivesSecondOpensNothingCases(): iterable
    {
        yield 'behind a suspension there: they stay where they were' => [
            static fn (self $test, string $userId) => $test->service(ChangeUserStatus::class)->suspend($userId),
            [self::FIRST],
        ];
        yield 'behind the end of the account' => [
            static fn (self $test, string $userId) => $test->service(ChangeUserStatus::class)->deactivate($userId),
            [],
        ];
        yield 'behind the other switch of a double click' => [
            static fn (self $test, string $userId) => $test->openSessionInTheSecond($userId),
            [self::SECOND],
        ];
        yield 'behind the end of their sessions' => [
            static fn (self $test, string $userId) => $test->service(RevokeAllSessions::class)->revoke($userId),
            [],
        ];
    }

    #[Test]
    #[DataProvider('provideWhatArrivesBehindASwitchEndsTheSessionItOpenedCases')]
    public function whatArrivesBehindASwitchEndsTheSessionItOpened(string $act, string $organizationId): void
    {
        $rival = $this->holding(
            static fn (self $test, string $userId) => $test->openSessionInTheSecond($userId),
            $act,
            $organizationId,
            $this->userId,
        );

        $this->assertSame('done', $this->outcomeOf($rival));
        $this->assertSame([], $this->activeSessions());
    }

    /** @return iterable<string, array{string, string}> */
    public static function provideWhatArrivesBehindASwitchEndsTheSessionItOpenedCases(): iterable
    {
        yield 'a suspension there' => ['suspend', self::SECOND];
        yield 'the operator closing the account' => ['deactivate', self::SECOND];
        yield 'the end of their sessions' => ['end-sessions', self::FIRST];
    }

    /**
     * It was admitted before the other tab moved. It finishes in the organization it was admitted in, and the next
     * request of that page is refused.
     */
    #[Test]
    public function aRequestAlreadyAdmittedEndsInTheOrganizationItWasAdmittedIn(): void
    {
        $outcome = null;
        $this->service(WhenAdmitted::class)->meanwhile(function () use (&$outcome): void {
            $outcome = $this->outcomeOf($this->rival('switch', self::SECOND, $this->sessionId));
        });
        $tag = $this->tag();

        $this->client->request(
            Request::METHOD_POST,
            '/api/v1/backoffice/banks',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_SESSION_TAG' => $tag],
            content: \json_encode(['name' => 'Half Way Bank', 'shortName' => 'HWB'], JSON_THROW_ON_ERROR),
        );

        self::assertResponseStatusCodeSame(201);
        $this->assertSame('done', $outcome);
        $this->assertSame([self::SECOND], $this->activeSessions());
        $this->assertSame([self::FIRST], $this->column('SELECT organization_id FROM bank'));
        $this->client->request(Request::METHOD_GET, '/api/v1/sessions', server: ['HTTP_X_SESSION_TAG' => $tag]);
        self::assertResponseStatusCodeSame(401);
    }

    /**
     * An administrator may act on a whole account only while nobody else has it, and that is asked again once the
     * person's row is held.
     */
    #[Test]
    #[DataProvider('provideAnActOnAnAccountThatJoinedAnotherOrganizationMeanwhileIsRefusedCases')]
    public function anActOnAnAccountThatJoinedAnotherOrganizationMeanwhileIsRefused(string $act): void
    {
        $administrator = $this->userId;
        $this->seatMember($administrator, self::FIRST, [Role::ADMIN->value]);

        $subject = Uuid::generate();
        $this->connection->executeStatement(
            'INSERT INTO identity_user (id, email, password_hash, status, failed_attempts, created_at, updated_at) '
            . "VALUES (CAST(:id AS uuid), :email, NULL, 'ACTIVE', 1, NOW(), NOW())",
            ['id' => $subject, 'email' => $subject . '@erpify.test'],
        );
        $this->seatMember($subject, self::FIRST, [Role::VIEWER->value]);

        $rival = $this->service(TransactionManager::class)->transactional(
            function () use ($act, $subject, $administrator): Process {
                $this->connection->fetchOne(
                    'SELECT id FROM identity_user WHERE id = CAST(? AS uuid) FOR UPDATE',
                    [$subject],
                );
                $this->service(GrantMembership::class)->grantIn(self::SECOND, $subject, Role::VIEWER);
                $rival = $this->rival($act, self::FIRST, $subject, $administrator);
                $this->untilItWaitsFor($this->connection, $rival);

                return $rival;
            },
        );

        $this->assertSame('account-not-manageable', $this->outcomeOf($rival));
        $this->assertSame(
            ['ACTIVE 1'],
            $this->column(
                "SELECT concat_ws(' ', status, failed_attempts) FROM identity_user WHERE id = CAST(? AS uuid)",
                [$subject],
            ),
        );
    }

    /** @return iterable<string, array{string}> */
    public static function provideAnActOnAnAccountThatJoinedAnotherOrganizationMeanwhileIsRefusedCases(): iterable
    {
        yield 'deactivate' => ['deactivate'];
        yield 'erase' => ['erase'];
        yield 'unlock' => ['unlock'];
        yield 'reset the second factor' => ['reset-second-factor'];
    }

    /**
     * @param Closure(self, string): void $first
     */
    private function holding(Closure $first, string $act, string $organizationId, string $subject): Process
    {
        return $this->service(TransactionManager::class)->transactional(
            function () use ($first, $act, $organizationId, $subject): Process {
                $first($this, $this->userId);
                $rival = $this->rival($act, $organizationId, $subject);
                $this->untilItWaitsFor($this->connection, $rival);

                return $rival;
            },
        );
    }

    /**
     * The move itself, without the browser it moves: there is no request here to keep the reference in.
     *
     * @SuppressWarnings("PHPMD.UnusedPrivateMethod") called by the closure of a data provider
     */
    private function openSessionInTheSecond(string $userId): void
    {
        $moved = (new MoveSessionToOrganization(
            $this->service(SessionRepository::class),
            new RecordingCurrentSessionReference(),
            $this->service(EventBus::class),
            $this->service(TransactionManager::class),
            $this->service(SessionSubjectLock::class),
        ))->move(SessionId::fromString($this->sessionId), $userId, self::SECOND);

        $this->assertTrue($moved);
    }

    private function tag(): string
    {
        return \Erpify\Iam\Session\Domain\SessionTag::of(
            SessionId::fromString($this->sessionId),
        );
    }

    /**
     * @return list<mixed> the organizations of the sessions that are live
     */
    private function activeSessions(): array
    {
        return $this->column("SELECT organization_id FROM iam_session WHERE status = 'ACTIVE'");
    }

    /**
     * @param list<string> $parameters
     *
     * @return list<mixed>
     */
    private function column(string $statement, array $parameters = []): array
    {
        return OwnerConnection::beside($this->connection)->fetchFirstColumn($statement, $parameters);
    }

    private function empty(): void
    {
        OwnerConnection::beside($this->connection)->executeStatement(
            'TRUNCATE bank, iam_invitation, iam_session, membership, organization, identity_user, event_store, '
            . 'audit_log CASCADE',
        );
    }
}
