<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine\DoctrineUserSearchRepository;
use Erpify\Iam\Invitation\Infrastructure\Persistence\Doctrine\DoctrineInvitationRepository;
use Erpify\Iam\Session\Domain\SessionId;
use Erpify\Iam\Session\Infrastructure\Persistence\Doctrine\DbalOrganizationSessions;
use Erpify\Iam\Session\Infrastructure\Persistence\Doctrine\DoctrineSessionRepository;
use Erpify\Organization\Membership\Infrastructure\Persistence\Doctrine\DbalPersonMemberships;
use Erpify\Organization\Membership\Infrastructure\Persistence\Doctrine\DoctrineMembershipRepository;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Search\Domain\Filter;
use Erpify\Shared\Search\Domain\Filters;
use Erpify\Shared\Search\Domain\SearchCriteria;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\DoctrineSearchEngine;
use Erpify\Shared\Tenancy\Infrastructure\Dbal\EachOrganization;
use Erpify\Shared\Tenancy\Infrastructure\Dbal\RowSecurityMiddleware;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\ErrorHandler\BufferingLogger;

/**
 * What every request and every sign-in reads of a person is reached through an index, over two organizations of people
 * among many empty ones, which the test seeds and analyzes: every table a plan reads, since a plan over one that is not
 * depends on when it was last analyzed. The statements are the ones the adapters sent, explained as the application's
 * role, so each plan carries the comparison of both policies.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") four adapters built over one logged connection
 */
#[CoversNothing]
final class PeoplePlanFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;
    use SeatsAnOrganization;

    /** Either finds the few invitations of one person, at the same cost, so the planner may take any of the two. */
    private const string INVITATIONS_OF_A_PERSON = 'idx_iam_invitation_invited_user_id or '
        . 'idx_iam_invitation_organization_invited_user';

    private const array PENDING_INVITATIONS_OF_AN_ORGANIZATION = [
        'uniq_iam_invitation_pending_address',
        self::INVITATIONS_OF_A_PERSON,
    ];

    /** So many that reading them all is well dearer than finding the hundred of an organization one by one. */
    private const int PEOPLE_ELSEWHERE = 39900;

    /** What the tests fill. */
    private const array FILLED = ['organization', 'identity_user', 'membership', 'iam_session', 'iam_invitation'];

    private Connection $connection;

    private EntityManager $entityManager;

    private BufferingLogger $sent;

    private string $organizationId = '';

    private string $userId = '';

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $manager = $this->service(EntityManagerInterface::class);
        // What earlier runs left makes reading a whole table dearer, and hides a plan that does.
        OwnerConnection::compact($manager->getConnection(), ...self::FILLED);
        $this->sent = new BufferingLogger();
        $this->connection = DriverManager::getConnection(
            $manager->getConnection()->getParams(),
            (clone $manager->getConnection()->getConfiguration())->setMiddlewares([
                new RowSecurityMiddleware($this->rowSecurity()),
                new Middleware($this->sent),
            ]),
        );
        $this->entityManager = new EntityManager($this->connection, $manager->getConfiguration());
        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
        $this->connection->close();
        // The logger prints what it still holds when it is destroyed.
        $this->sent->cleanLogs();
        parent::tearDown();
    }

    #[Test]
    public function whatIsReadBeforeTheOrganizationIsKnownComesFromAnIndex(): void
    {
        $this->seedTwoOrganizations(here: 5000, elsewhere: 5000);
        $this->service(ScopedTenantContext::class)->reset();
        $sessionId = $this->idIn('iam_session', 'user_id');
        $invitationId = $this->idIn('iam_invitation', 'invited_user_id');
        $sessions = $this->sessions();
        $invitations = $this->invitations();
        $memberships = new DoctrineMembershipRepository($this->entityManager, $this->rowSecurity());

        $this->assertSame([
            'findActiveById' => ['iam_session_pkey'],
            'lockActiveById' => ['iam_session_pkey'],
            'findByUserId of the sessions' => ['idx_iam_session_user_id_status'],
            'lockActiveForUser' => ['idx_iam_session_user_id_status'],
            'revokeAllForUser' => ['idx_iam_session_user_id_status'],
            'deleteAllForUser' => ['idx_iam_session_user_id_status'],
            'findByIdFresh' => ['iam_invitation_pkey'],
            'findByIdForUpdate' => ['iam_invitation_pkey'],
            'findSentByInvitedUserForUpdate' => [self::INVITATIONS_OF_A_PERSON],
            'lastOpenedBy' => ['idx_iam_session_user_id_status'],
            'of the memberships a person may switch to' => [
                'uniq_membership_user_id_organization_id',
                'organization_pkey',
            ],
            'standingsOf' => ['uniq_membership_user_id_organization_id'],
            'findInForUpdate' => ['uniq_membership_user_id_organization_id'],
        ], \array_map($this->indexesReadBy(...), [
            'findActiveById' => static fn (): mixed => $sessions->findActiveById(SessionId::fromString($sessionId)),
            'lockActiveById' => static fn (): mixed => $sessions->lockActiveById(SessionId::fromString($sessionId)),
            'findByUserId of the sessions' => fn (): mixed => $sessions->findByUserId($this->userId),
            'lockActiveForUser' => fn (): mixed => $sessions->lockActiveForUser($this->userId),
            'revokeAllForUser' => fn (): mixed => $sessions->revokeAllForUser($this->userId),
            'deleteAllForUser' => fn (): mixed => $sessions->deleteAllForUser($this->userId),
            'findByIdFresh' => static fn (): mixed => $invitations->findByIdFresh($invitationId),
            'findByIdForUpdate' => fn (): mixed => $invitations->findByIdForUpdate(
                $this->organizationId,
                $invitationId,
            ),
            'findSentByInvitedUserForUpdate' => fn (): mixed => $invitations->findSentByInvitedUserForUpdate(
                $this->organizationId,
                $this->userId,
            ),
            'lastOpenedBy' => fn (): mixed => (new DbalOrganizationSessions(
                $this->connection,
                $this->service(Clock::class),
                $this->rowSecurity(),
            ))->lastOpenedBy($this->userId),
            'of the memberships a person may switch to' => fn (): mixed => (new DbalPersonMemberships(
                $this->connection,
                $this->rowSecurity(),
            ))->of($this->userId),
            'standingsOf' => fn (): mixed => $memberships->standingsOf($this->userId),
            'findInForUpdate' => fn (): mixed => $memberships->findInForUpdate(
                $this->organizationId,
                $this->userId,
            ),
        ]));
    }

    /**
     * The register is the people of one organization, however many another one has. An organization that is most of the
     * installation is read whole, and that is the cheaper plan for it.
     */
    #[Test]
    public function thePageOfTheRegisterReadsThePeopleOfTheOrganizationAndNobodyElse(): void
    {
        $this->seedTwoOrganizations(here: 100, elsewhere: self::PEOPLE_ELSEWHERE);
        $this->service(ScopedTenantContext::class)->enter($this->organizationId);
        $memberships = new DoctrineMembershipRepository($this->entityManager, $this->rowSecurity());
        $register = new DoctrineUserSearchRepository($this->entityManager, $this->service(DoctrineSearchEngine::class));

        $page = $this->indexesReadBy(fn (): mixed => $register->search(
            $this->organizationId,
            new SearchCriteria(limit: 25, sort: 'createdAt'),
        ));

        $this->assertContains('identity_user_pkey', $page);
        $this->assertContains('idx_membership_organization_id', $page);
        $this->assertSame(
            ['idx_membership_organization_id'],
            $this->indexesReadBy(fn (): mixed => $memberships->administratorsOf($this->organizationId)),
        );
    }

    /**
     * The view has no index of its own to sort by, so what each order and the filter have to keep is the
     * organization's, on its members and on its pending invitations. Those have one status for all, so a filter by
     * another leaves them unread.
     */
    #[Test]
    public function everyOrderAndTheFilterOfTheRegisterReadTheOrganizationByItsIndex(): void
    {
        $this->seedTwoOrganizations(here: 100, elsewhere: self::PEOPLE_ELSEWHERE);
        $this->service(ScopedTenantContext::class)->enter($this->organizationId);
        $register = new DoctrineUserSearchRepository($this->entityManager, $this->service(DoctrineSearchEngine::class));
        $active = new Filters(Filter::eq('status', 'ACTIVE'));

        $pages = [
            new SearchCriteria(limit: 25, sort: 'email'),
            new SearchCriteria(limit: 25, sort: 'status'),
            new SearchCriteria(limit: 25, sort: 'updatedAt'),
            new SearchCriteria(limit: 25, filters: $active, sort: 'createdAt'),
        ];

        foreach ($pages as $criteria) {
            $indexes = $this->indexesReadBy(fn (): mixed => $register->search($this->organizationId, $criteria));

            $this->assertContains('idx_membership_organization_id', $indexes);
            $this->assertSame(
                $criteria->filters === $active,
                [] === \array_intersect(self::PENDING_INVITATIONS_OF_AN_ORGANIZATION, $indexes),
            );
        }
    }

    /**
     * @param callable(): mixed $read
     *
     * @return list<string>
     */
    private function indexesReadBy(callable $read): array
    {
        $indexes = [];

        foreach ($this->plansOf($read) as $plan) {
            $this->assertStringNotContainsString('"Node Type": "Seq Scan"', $plan);
            $this->assertNotSame(0, \preg_match_all('/"Index Name": "([^"]+)"/', $plan, $named), $plan);
            $indexes = [...$indexes, ...\array_map($this->namedWithItsEqual(...), $named[1])];
        }

        return \array_values(\array_unique($indexes));
    }

    private function namedWithItsEqual(string $index): string
    {
        return \in_array($index, \explode(' or ', self::INVITATIONS_OF_A_PERSON), true)
            ? self::INVITATIONS_OF_A_PERSON
            : $index;
    }

    /**
     * Each statement is explained where it was sent, with the same person, session or invitation proven.
     *
     * @param callable(): mixed $read
     *
     * @return list<string>
     */
    private function plansOf(callable $read): array
    {
        $this->sent->cleanLogs();
        $this->entityManager->clear();
        $read();

        /** @var list<array{string, string, array{sql?: string, params?: array<int, mixed>}}> $statements */
        $statements = $this->sent->cleanLogs();
        $plans = [];

        foreach ($statements as [, , $context]) {
            $sql = $context['sql'] ?? '';

            if (1 !== \preg_match('/\b(?:FROM|UPDATE) (?:iam_|membership|identity_user|organization_people)/', $sql)) {
                continue;
            }

            $explain = fn (): mixed => $this->connection->fetchOne(
                'EXPLAIN (FORMAT JSON) ' . $sql,
                \array_values($context['params'] ?? []),
            );
            $plan = \str_contains($sql, 'organization_id = ?')
                ? $this->rowSecurity()->actingFor($this->organizationId, $explain)
                : $this->rowSecurity()->provenBy($this->userId, $explain);
            $this->assertIsString($plan);
            $plans[] = $sql . "\n" . $plan;
        }

        return $plans;
    }

    private function sessions(): DoctrineSessionRepository
    {
        return new DoctrineSessionRepository(
            $this->entityManager,
            $this->service(Clock::class),
            $this->rowSecurity(),
        );
    }

    private function invitations(): DoctrineInvitationRepository
    {
        return new DoctrineInvitationRepository(
            $this->entityManager,
            $this->rowSecurity(),
            $this->service(EachOrganization::class),
        );
    }

    private function idIn(string $table, string $column): string
    {
        $id = $this->rowSecurity()->provenBy($this->userId, fn (): mixed => $this->connection->fetchOne(
            \sprintf('SELECT id FROM %s WHERE %s = ? LIMIT 1', $table, $column),
            [$this->userId],
        ));
        $this->assertIsString($id);

        return $id;
    }

    private function seedTwoOrganizations(int $here, int $elsewhere): void
    {
        $this->organizationId = Uuid::generate();
        $this->userId = $this->seed($this->organizationId, $here);
        $this->seed(Uuid::generate(), $elsewhere);
        // Enough of them that finding one by its key is cheaper than reading them all.
        $this->connection->executeStatement(
            'INSERT INTO organization (id, name, created_at, updated_at) '
            . "SELECT gen_random_uuid(), 'Plan', now(), now() FROM generate_series(1, 1000)",
        );

        foreach (self::FILLED as $table) {
            OwnerConnection::letAnalyze($this->connection, $table);
        }
    }

    /** @return string one of the people it seeded */
    private function seed(string $organizationId, int $people): string
    {
        $this->connection->executeStatement(
            "INSERT INTO organization (id, name, created_at, updated_at) VALUES (?, 'Plan', now(), now())",
            [$organizationId],
        );
        $this->connection->executeStatement(
            'INSERT INTO identity_user (id, email, status, failed_attempts, created_at, updated_at) '
            . "SELECT gen_random_uuid(), md5(g::text || CAST(:o AS TEXT)) || '@plan.test', 'ACTIVE', 0, "
            . " now() - g * interval '1 minute', now() "
            . 'FROM generate_series(1, ' . $people . ') g',
            ['o' => $organizationId],
        );

        return $this->rowSecurity()->actingFor($organizationId, function () use ($organizationId, $people): string {
            $statements = [
                'INSERT INTO membership (id, user_id, organization_id, created_at, updated_at) '
                . 'SELECT gen_random_uuid(), u.id, CAST(:o AS UUID), now(), now() FROM identity_user u '
                . "WHERE u.email LIKE '%@plan.test' "
                . "AND u.email IN (SELECT md5(g::text || CAST(:o AS TEXT)) || '@plan.test' "
                . 'FROM generate_series(1, ' . $people . ') g)',
                'INSERT INTO iam_session (id, user_id, organization_id, status, device, expires_at, created_at, '
                . 'updated_at) '
                . "SELECT gen_random_uuid(), m.user_id, m.organization_id, 'ACTIVE', 'plan', "
                . "now() + interval '99 years', "
                . 'now(), now() FROM membership m, generate_series(1, 3) WHERE m.organization_id = CAST(:o AS UUID)',
                'INSERT INTO iam_invitation (id, organization_id, invited_user_id, token_hash, expires_at, status, '
                . 'address, roles, created_at, updated_at) '
                . "SELECT gen_random_uuid(), m.organization_id, m.user_id, md5(m.id::text), now(), 'SENT', "
                . "m.user_id || '@plan.test', '[\"VIEWER\"]', now(), now() FROM membership m "
                . 'WHERE m.organization_id = CAST(:o AS UUID)',
            ];

            foreach ($statements as $statement) {
                $this->connection->executeStatement($statement, ['o' => $organizationId]);
            }

            $person = $this->connection->fetchOne('SELECT user_id FROM membership LIMIT 1');
            $this->assertIsString($person);

            return $person;
        });
    }
}
