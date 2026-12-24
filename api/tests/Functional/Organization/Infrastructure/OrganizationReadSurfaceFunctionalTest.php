<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Organization\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Organization\Membership\Domain\Entity\Membership;
use Erpify\Organization\Membership\Infrastructure\Controller\OrganizationMemberSearchController;
use Erpify\Organization\Membership\Infrastructure\Persistence\Doctrine\DoctrineOrganizationMemberSearchRepository;
use Erpify\Organization\Organization\Domain\Entity\Organization;
use Erpify\Organization\Organization\Infrastructure\Controller\OrganizationGetController;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\DataFixtures\UserFixtureFactory;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Functional\AuthenticatesFunctionalRequests;
use Erpify\Tests\Support\PHPUnit\FreezeSystemClockExtension;
use JsonException;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The organization read surface against real Postgres, with TWO organizations in the store. One organization
 * per installation is an operating fact rather than a schema one, so nothing but a test seeding a second
 * organization can show that both reads are scoped by the caller's membership: a read that answered with
 * "the installation's organization", or a member list that forgot its `WHERE`, is green over a single
 * organization.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 * @SuppressWarnings("PHPMD.TooManyPublicMethods")
 */
#[CoversClass(OrganizationGetController::class)]
#[CoversClass(OrganizationMemberSearchController::class)]
#[CoversClass(DoctrineOrganizationMemberSearchRepository::class)]
final class OrganizationReadSurfaceFunctionalTest extends WebTestCase
{
    use AuthenticatesFunctionalRequests;

    private const string PROFILE = '/api/v1/organization';

    private const string MEMBERS = '/api/v1/organization/members';

    private const string OWN_ORGANIZATION_ID = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4b01';

    private const string OTHER_ORGANIZATION_ID = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4b02';

    private const string SEEDED_EMAIL_PATTERN = 'orgread-%@erpify.test';

    private const string AUDITOR_EMAIL = 'orgread-auditor@erpify.test';

    /** The members seeded into the caller's organization, in the order `sort()` gives their emails. */
    private const array OWN_SEEDED = [
        'orgread-own-1@erpify.test',
        'orgread-own-2@erpify.test',
        'orgread-own-3@erpify.test',
        'orgread-own-early@erpify.test',
    ];

    private KernelBrowser $client;

    #[Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->forgetTheSeed();

        $entityManager = $this->entityManager();
        $entityManager->persist(Organization::provision(self::OWN_ORGANIZATION_ID, 'Own Organization'));
        $entityManager->persist(Organization::provision(self::OTHER_ORGANIZATION_ID, 'Other Organization'));
        $entityManager->flush();

        // Four members granted at one instant — under the pinned suite clock every membership shares its
        // `created_at`, so their order is decided by the id tie-break alone — and a fifth granted earlier.
        SystemClock::set(FixedClock::at('2031-02-03 04:05:06'));
        $this->seedMember('orgread-own-early@erpify.test', self::OWN_ORGANIZATION_ID, [], 'INVITED');
        FreezeSystemClockExtension::pin();
        $this->seedMember('orgread-own-1@erpify.test', self::OWN_ORGANIZATION_ID, [Role::VIEWER->value], 'SUSPENDED');
        $this->seedMember(
            'orgread-own-2@erpify.test',
            self::OWN_ORGANIZATION_ID,
            [Role::EDITOR->value, Role::VIEWER->value],
            'DEACTIVATED',
        );
        $this->seedMember('orgread-own-3@erpify.test', self::OWN_ORGANIZATION_ID, [], 'REVOKED');
        $this->seedMember('orgread-other-1@erpify.test', self::OTHER_ORGANIZATION_ID, [Role::ADMIN->value]);
        $entityManager->clear();
    }

    protected function tearDown(): void
    {
        FreezeSystemClockExtension::pin();
        $this->forgetTheSeed();
        parent::tearDown();
    }

    /**
     * @throws JsonException
     */
    public function testTheProfileIsTheCallersOrganizationAndStatesOnlyWhatTheAggregateHolds(): void
    {
        $this->signInAsAdministratorOf(self::OWN_ORGANIZATION_ID);

        $body = $this->get(self::PROFILE);

        self::assertResponseIsSuccessful();
        $data = $this->object($body, 'data');
        $this->assertSame(['id', 'name', 'createdAt', 'updatedAt'], \array_keys($data));
        $this->assertSame(self::OWN_ORGANIZATION_ID, $this->value($data, 'id'));
        $this->assertSame('Own Organization', $this->value($data, 'name'));
    }

    /**
     * @throws JsonException
     */
    public function testTheProfileFollowsTheMembershipWhenTheCallerBelongsToTheOtherOrganization(): void
    {
        $this->signInAsAdministratorOf(self::OTHER_ORGANIZATION_ID);

        $data = $this->object($this->get(self::PROFILE), 'data');

        $this->assertSame(self::OTHER_ORGANIZATION_ID, $this->value($data, 'id'));
    }

    /**
     * @throws JsonException
     */
    public function testAReadTierMemberReadsTheProfile(): void
    {
        $this->authenticateClient($this->client);
        $this->admitTheCallerTo(self::FUNCTIONAL_USER_EMAIL, self::OWN_ORGANIZATION_ID);

        $data = $this->object($this->get(self::PROFILE), 'data');

        self::assertResponseIsSuccessful();
        $this->assertSame(self::OWN_ORGANIZATION_ID, $this->value($data, 'id'));
    }

    /**
     * An audit reader holds no rung of the ladder, so the tier verb never reaches it — at the route, not
     * only in the policy.
     *
     * @throws JsonException
     */
    public function testAnAuditReaderAloneIsRefusedTheProfile(): void
    {
        $this->authenticateAs($this->client, self::AUDITOR_EMAIL, [Role::AUDIT_READER->value]);
        $this->admitTheCallerTo(self::AUDITOR_EMAIL, self::OWN_ORGANIZATION_ID);

        $problem = $this->get(self::PROFILE);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->assertSame('forbidden', $problem['type'] ?? null);
    }

    /**
     * One answer for a caller with no membership, whichever route asked.
     *
     * @throws JsonException
     */
    public function testACallerWithNoMembershipHasNoOrganizationOnEitherRoute(): void
    {
        $this->authenticateAdminClient($this->client);

        foreach ([self::PROFILE, self::MEMBERS] as $route) {
            $problem = $this->get($route);

            self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
            $this->assertSame('organization-not-found', $problem['type'] ?? null);
        }
    }

    /**
     * Every membership whose identity exists is listed, whatever state that identity is in — the register
     * shows an invited, suspended, deactivated or revoked identity too — and no member of the other
     * organization appears.
     *
     * @throws JsonException
     */
    public function testTheMembersAreThoseOfTheCallersOrganizationWhateverTheirStatus(): void
    {
        $this->signInAsAdministratorOf(self::OWN_ORGANIZATION_ID);

        $body = $this->get(self::MEMBERS . '?limit=100');

        self::assertResponseIsSuccessful();
        $statuses = \array_column($this->rows($body), 'status', 'email');
        \ksort($statuses);
        $this->assertSame(
            [
                self::FUNCTIONAL_ADMIN_EMAIL => 'ACTIVE',
                'orgread-own-1@erpify.test' => 'SUSPENDED',
                'orgread-own-2@erpify.test' => 'DEACTIVATED',
                'orgread-own-3@erpify.test' => 'REVOKED',
                'orgread-own-early@erpify.test' => 'INVITED',
            ],
            $statuses,
        );
    }

    /**
     * @throws JsonException
     */
    public function testAMemberRowCarriesTheIdentityDisplayDataAndNothingElse(): void
    {
        $this->signInAsAdministratorOf(self::OWN_ORGANIZATION_ID);

        $rows = \array_column($this->rows($this->get(self::MEMBERS . '?limit=100')), null, 'email');
        $this->assertArrayHasKey('orgread-own-2@erpify.test', $rows);
        $this->assertArrayHasKey('orgread-own-early@erpify.test', $rows);
        $row = $rows['orgread-own-2@erpify.test'];
        $early = $rows['orgread-own-early@erpify.test'];

        $this->assertSame(['userId', 'email', 'status', 'roles', 'joinedAt'], \array_keys($row));
        $this->assertSame([Role::EDITOR->value, Role::VIEWER->value], $this->value($row, 'roles'));
        $this->assertSame($this->userIdOf('orgread-own-2@erpify.test'), $this->value($row, 'userId'));
        $this->assertSame('2031-02-03T04:05:06+00:00', $early['joinedAt'] ?? null);
    }

    /**
     * A membership binding an id no identity backs — an erasure not yet reconciled — lists nobody. The
     * request still succeeds, and the page is one row shorter than the memberships it was cut from.
     *
     * @throws JsonException
     */
    public function testAMembershipWhoseIdentityIsGoneIsNotListed(): void
    {
        $this->signInAsAdministratorOf(self::OWN_ORGANIZATION_ID);
        $orphanUserId = Uuid::generate();
        $this->entityManager()->persist(
            Membership::grant(Uuid::generate(), $orphanUserId, self::OWN_ORGANIZATION_ID),
        );
        $this->entityManager()->flush();

        $body = $this->get(self::MEMBERS . '?limit=100&paginationMode=detailed');

        self::assertResponseIsSuccessful();
        $this->assertNotContains($orphanUserId, \array_column($this->rows($body), 'userId'));
        $this->assertCount(5, $this->rows($body));
        // The total counts memberships, the orphan included: it is the page's navigation, not a head count.
        $this->assertSame(6, $this->value($this->object($body, 'pagination'), 'count'));
    }

    /**
     * One row a page, following the server's links verbatim: every member of the organization is visited
     * exactly once in either direction, although four of the five were granted at the same instant and are
     * told apart by the id tie-break alone, and walking `prev` from the last page retraces the same rows.
     *
     * @throws JsonException
     */
    #[DataProvider('provideTheKeysetWalkVisitsEveryMemberOnceCases')]
    public function testTheKeysetWalkVisitsEveryMemberOnce(string $query): void
    {
        $this->signInAsAdministratorOf(self::OWN_ORGANIZATION_ID);

        $forward = [];
        $page = $this->get(self::MEMBERS . $query);

        while (true) {
            self::assertResponseIsSuccessful();
            $forward = [...$forward, ...$this->emails($page)];
            $next = $this->link($page, 'next');

            if (null === $next) {
                break;
            }

            $this->assertStringStartsWith(self::MEMBERS . '?', $next);
            $this->assertLessThan(10, \count($forward), 'The walk does not terminate.');
            $page = $this->get($next);
        }

        $visited = $forward;
        \sort($visited);
        $this->assertSame([self::FUNCTIONAL_ADMIN_EMAIL, ...self::OWN_SEEDED], $visited);

        $backward = $this->emails($page);

        while (null !== ($prev = $this->link($page, 'prev'))) {
            $page = $this->get($prev);
            self::assertResponseIsSuccessful();
            $backward = [...$this->emails($page), ...$backward];
            $this->assertLessThan(10, \count($backward), 'The walk back does not terminate.');
        }

        $this->assertSame($forward, $backward);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideTheKeysetWalkVisitsEveryMemberOnceCases(): iterable
    {
        yield 'default order' => ['?limit=1'];

        yield 'joinedAt ascending' => ['?sort=joinedAt&direction=ASC&limit=1'];

        yield 'joinedAt descending' => ['?sort=joinedAt&direction=DESC&limit=1'];
    }

    /**
     * @throws JsonException
     */
    public function testJoinedAtAscendingPutsTheEarliestMembershipFirst(): void
    {
        $this->signInAsAdministratorOf(self::OWN_ORGANIZATION_ID);

        $emails = $this->emails($this->get(self::MEMBERS . '?sort=joinedAt&direction=ASC&limit=1'));

        $this->assertSame(['orgread-own-early@erpify.test'], $emails);
    }

    /**
     * The cursor is signed, not encrypted, and travels in the query string of every `next`/`prev` link. It
     * carries the membership's instant and the membership's own id — neither names a person.
     *
     * @throws JsonException
     */
    public function testACursorOfThisRouteNamesNoPerson(): void
    {
        $this->signInAsAdministratorOf(self::OWN_ORGANIZATION_ID);

        $page = $this->get(self::MEMBERS . '?sort=joinedAt&direction=DESC&limit=1');
        $next = $this->link($page, 'next');
        $this->assertIsString($next);

        $payload = \sodium_base642bin(
            \explode('.', $this->cursorOf($next))[0],
            \SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING,
        );

        $this->assertJson($payload);
        $row = $this->rows($page)[0] ?? [];
        $email = $row['email'] ?? null;
        $userId = $row['userId'] ?? null;
        $this->assertIsString($email);
        $this->assertIsString($userId);
        $this->assertStringNotContainsString($email, $payload);
        $this->assertStringNotContainsString($userId, $payload);
        $this->assertStringNotContainsString('@', \urldecode($next));
    }

    /**
     * @throws JsonException
     */
    public function testACursorMintedUnderAnotherLimitOrOnAnotherRouteIsRefused(): void
    {
        $this->signInAsAdministratorOf(self::OWN_ORGANIZATION_ID);

        $next = $this->link($this->get(self::MEMBERS . '?limit=1'), 'next');
        $this->assertIsString($next);

        $otherLimit = $this->get(self::MEMBERS . '?limit=2&after=' . \rawurlencode($this->cursorOf($next)));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->assertSame('invalid-cursor', $otherLimit['type'] ?? null);

        $usersNext = $this->link($this->get('/api/v1/backoffice/users?limit=1'), 'next');
        $this->assertIsString($usersNext);

        $otherRoute = $this->get(self::MEMBERS . '?limit=1&after=' . \rawurlencode($this->cursorOf($usersNext)));
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->assertSame('invalid-cursor', $otherRoute['type'] ?? null);
    }

    /**
     * @throws JsonException
     */
    #[DataProvider('provideWhatTheRouteDoesNotPublishIsRefusedCases')]
    public function testWhatTheRouteDoesNotPublishIsRefused(string $query, string $type): void
    {
        $this->signInAsAdministratorOf(self::OWN_ORGANIZATION_ID);

        $problem = $this->get(self::MEMBERS . $query);

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->assertSame($type, $problem['type'] ?? null);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideWhatTheRouteDoesNotPublishIsRefusedCases(): iterable
    {
        yield 'a filter on the email' => [
            '?filters[0][field]=email&filters[0][operator]=eq&filters[0][value]=orgread-own-1@erpify.test',
            'unknown-search-field',
        ];

        yield 'a filter on the status' => [
            '?filters[0][field]=status&filters[0][operator]=eq&filters[0][value]=ACTIVE',
            'unknown-search-field',
        ];

        yield 'a sort on the email' => ['?sort=email', 'unknown-sort-field'];

        yield 'a sort on the roles' => ['?sort=roles', 'unknown-sort-field'];
    }

    /**
     * A manager belongs to the organization and reads its profile, and is still refused the list: the rows
     * are person data, governed by the permission that governs the users register.
     *
     * @throws JsonException
     */
    public function testAMemberWithoutTheRegisterPermissionIsRefusedTheMembers(): void
    {
        $this->authenticateClient($this->client);
        $this->admitTheCallerTo(self::FUNCTIONAL_USER_EMAIL, self::OWN_ORGANIZATION_ID);

        $problem = $this->get(self::MEMBERS);

        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
        $this->assertSame('forbidden', $problem['type'] ?? null);
    }

    private function signInAsAdministratorOf(string $organizationId): void
    {
        $this->authenticateAdminClient($this->client);
        $this->admitTheCallerTo(self::FUNCTIONAL_ADMIN_EMAIL, $organizationId);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function link(array $body, string $direction): ?string
    {
        $link = $this->value($this->object($this->object($body, 'pagination'), 'links'), $direction);

        if (null === $link) {
            return null;
        }

        $this->assertIsString($link);

        return $link;
    }

    private function cursorOf(string $link): string
    {
        \parse_str((string) \parse_url($link, \PHP_URL_QUERY), $query);
        $cursor = $query['after'] ?? null;
        $this->assertIsString($cursor);

        return $cursor;
    }

    /**
     * @param list<string> $roles
     */
    private function seedMember(
        string $email,
        string $organizationId,
        array $roles,
        string $status = 'ACTIVE',
    ): void {
        $userId = Uuid::generate();
        $entityManager = $this->entityManager();
        $entityManager->persist(UserFixtureFactory::create($userId, $email, 'seed-password', $roles, $status));
        $entityManager->flush();
        $entityManager->persist(Membership::grant(Uuid::generate(), $userId, $organizationId));
        $entityManager->flush();
    }

    private function admitTheCallerTo(string $email, string $organizationId): void
    {
        $entityManager = $this->entityManager();
        $entityManager->persist(Membership::grant(Uuid::generate(), $this->userIdOf($email), $organizationId));
        $entityManager->flush();
        $entityManager->clear();
    }

    private function userIdOf(string $email): string
    {
        $id = $this->connection()->fetchOne('SELECT id FROM identity_user WHERE email = :email', ['email' => $email]);
        $this->assertIsString($id);

        return $id;
    }

    /**
     * Memberships first — they are what points at the organizations and at the identities. The two shared
     * functional identities are kept and only their membership is dropped, so no other class inherits a
     * caller this one admitted to an organization that no longer exists.
     */
    private function forgetTheSeed(): void
    {
        $connection = $this->connection();

        $connection->executeStatement(
            'DELETE FROM membership WHERE organization_id IN (CAST(:own AS UUID), CAST(:other AS UUID)) '
            . 'OR user_id IN (SELECT id FROM identity_user WHERE email IN (:admin, :user))',
            [
                'own' => self::OWN_ORGANIZATION_ID,
                'other' => self::OTHER_ORGANIZATION_ID,
                'admin' => self::FUNCTIONAL_ADMIN_EMAIL,
                'user' => self::FUNCTIONAL_USER_EMAIL,
            ],
        );
        $connection->executeStatement(
            'DELETE FROM identity_user WHERE email LIKE :pattern',
            ['pattern' => self::SEEDED_EMAIL_PATTERN],
        );
        $connection->executeStatement(
            'DELETE FROM organization WHERE id IN (CAST(:own AS UUID), CAST(:other AS UUID))',
            ['own' => self::OWN_ORGANIZATION_ID, 'other' => self::OTHER_ORGANIZATION_ID],
        );
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }

    private function connection(): Connection
    {
        return $this->entityManager()->getConnection();
    }

    /**
     * @throws JsonException
     *
     * @return array<string, mixed>
     */
    private function get(string $url): array
    {
        $this->client->request(Request::METHOD_GET, $url);

        $decoded = \json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function object(array $body, string $key): array
    {
        $this->assertArrayHasKey($key, $body);
        $value = $body[$key];
        $this->assertIsArray($value);

        /** @var array<string, mixed> $value */
        return $value;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function value(array $body, string $key): mixed
    {
        $this->assertArrayHasKey($key, $body);

        return $body[$key];
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return list<array<string, mixed>>
     */
    private function rows(array $body): array
    {
        $this->assertArrayHasKey('data', $body);
        $rows = $body['data'];
        $this->assertIsList($rows);

        $members = [];

        foreach ($rows as $row) {
            $this->assertIsArray($row);
            /** @var array<string, mixed> $row */
            $members[] = $row;
        }

        return $members;
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return list<mixed>
     */
    private function emails(array $body): array
    {
        return \array_column($this->rows($body), 'email');
    }
}
