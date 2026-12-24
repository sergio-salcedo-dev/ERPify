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
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\DataFixtures\UserFixtureFactory;
use Erpify\Tests\Functional\AuthenticatesFunctionalRequests;
use JsonException;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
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

        $this->seedMember('orgread-own-1@erpify.test', self::OWN_ORGANIZATION_ID, [Role::VIEWER->value]);
        $this->seedMember(
            'orgread-own-2@erpify.test',
            self::OWN_ORGANIZATION_ID,
            [Role::EDITOR->value, Role::VIEWER->value],
        );
        $this->seedMember('orgread-other-1@erpify.test', self::OTHER_ORGANIZATION_ID, [Role::ADMIN->value]);
        $entityManager->clear();
    }

    protected function tearDown(): void
    {
        $this->forgetTheSeed();
        parent::tearDown();
    }

    /**
     * @throws JsonException
     */
    public function testTheProfileIsTheCallersOrganizationAndStatesOnlyWhatTheAggregateHolds(): void
    {
        $this->authenticateAdminClient($this->client);
        $this->admitTheCallerTo(self::FUNCTIONAL_ADMIN_EMAIL, self::OWN_ORGANIZATION_ID);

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
        $this->authenticateAdminClient($this->client);
        $this->admitTheCallerTo(self::FUNCTIONAL_ADMIN_EMAIL, self::OTHER_ORGANIZATION_ID);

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
     * @throws JsonException
     */
    public function testACallerWithNoMembershipHasNoProfileToRead(): void
    {
        $this->authenticateAdminClient($this->client);

        $problem = $this->get(self::PROFILE);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->assertSame('organization-not-found', $problem['type'] ?? null);
    }

    /**
     * @throws JsonException
     */
    public function testTheMembersAreThoseOfTheCallersOrganizationAndNoOther(): void
    {
        $this->authenticateAdminClient($this->client);
        $this->admitTheCallerTo(self::FUNCTIONAL_ADMIN_EMAIL, self::OWN_ORGANIZATION_ID);

        $body = $this->get(self::MEMBERS . '?sort=email&direction=ASC&limit=100');

        self::assertResponseIsSuccessful();
        $this->assertSame(
            [self::FUNCTIONAL_ADMIN_EMAIL, 'orgread-own-1@erpify.test', 'orgread-own-2@erpify.test'],
            $this->emails($body),
        );
    }

    /**
     * @throws JsonException
     */
    public function testAMemberRowCarriesTheIdentityDisplayDataAndNeverTheMembershipId(): void
    {
        $this->authenticateAdminClient($this->client);
        $this->admitTheCallerTo(self::FUNCTIONAL_ADMIN_EMAIL, self::OWN_ORGANIZATION_ID);

        $rows = $this->rows($this->get(self::MEMBERS . '?sort=email&direction=DESC&limit=1'));

        $this->assertCount(1, $rows);
        $this->assertSame(['userId', 'email', 'status', 'roles', 'joinedAt'], \array_keys($rows[0]));
        $this->assertSame('orgread-own-2@erpify.test', $this->value($rows[0], 'email'));
        $this->assertSame('ACTIVE', $this->value($rows[0], 'status'));
        $this->assertSame([Role::EDITOR->value, Role::VIEWER->value], $this->value($rows[0], 'roles'));
        $this->assertSame($this->userIdOf('orgread-own-2@erpify.test'), $this->value($rows[0], 'userId'));
    }

    /**
     * Navigation uses the server-composed links verbatim, and every page stays inside the caller's
     * organization: the scoping predicate has to survive the keyset predicate the engine adds beside it.
     *
     * @throws JsonException
     */
    public function testTheKeysetWalkStaysInsideTheCallersOrganization(): void
    {
        $this->authenticateAdminClient($this->client);
        $this->admitTheCallerTo(self::FUNCTIONAL_ADMIN_EMAIL, self::OWN_ORGANIZATION_ID);

        $first = $this->get(self::MEMBERS . '?sort=email&direction=ASC&limit=2');
        $next = $this->value($this->object($this->object($first, 'pagination'), 'links'), 'next');

        $this->assertIsString($next);
        $this->assertStringStartsWith(self::MEMBERS . '?', $next);

        $second = $this->get($next);

        self::assertResponseIsSuccessful();
        $this->assertSame(
            [self::FUNCTIONAL_ADMIN_EMAIL, 'orgread-own-1@erpify.test', 'orgread-own-2@erpify.test'],
            [...$this->emails($first), ...$this->emails($second)],
        );
        $this->assertNull($this->value($this->object($this->object($second, 'pagination'), 'links'), 'next'));
    }

    /**
     * With no `sort` the engine orders by the membership's own columns, which the projection has to expose
     * for the cursor to be built at all; the walk still visits each member of the organization exactly once.
     *
     * @throws JsonException
     */
    public function testTheDefaultOrderWalksEveryMemberOnce(): void
    {
        $this->authenticateAdminClient($this->client);
        $this->admitTheCallerTo(self::FUNCTIONAL_ADMIN_EMAIL, self::OWN_ORGANIZATION_ID);

        $first = $this->get(self::MEMBERS . '?limit=2');
        $next = $this->value($this->object($this->object($first, 'pagination'), 'links'), 'next');
        $this->assertIsString($next);

        $second = $this->get($next);

        self::assertResponseIsSuccessful();
        $visited = [...$this->emails($first), ...$this->emails($second)];
        \sort($visited);
        $this->assertSame(
            [self::FUNCTIONAL_ADMIN_EMAIL, 'orgread-own-1@erpify.test', 'orgread-own-2@erpify.test'],
            $visited,
        );
    }

    /**
     * The list publishes no filter, so a person's email cannot be made to travel in its query string.
     *
     * @throws JsonException
     */
    public function testNoFilterIsPublished(): void
    {
        $this->authenticateAdminClient($this->client);
        $this->admitTheCallerTo(self::FUNCTIONAL_ADMIN_EMAIL, self::OWN_ORGANIZATION_ID);

        $problem = $this->get(
            self::MEMBERS
            . '?filters[0][field]=email&filters[0][operator]=eq&filters[0][value]=orgread-own-1@erpify.test',
        );

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->assertSame('unknown-search-field', $problem['type'] ?? null);
    }

    /**
     * @throws JsonException
     */
    public function testAnUnpublishedSortIsRefused(): void
    {
        $this->authenticateAdminClient($this->client);
        $this->admitTheCallerTo(self::FUNCTIONAL_ADMIN_EMAIL, self::OWN_ORGANIZATION_ID);

        $problem = $this->get(self::MEMBERS . '?sort=roles');

        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->assertSame('unknown-sort-field', $problem['type'] ?? null);
    }

    /**
     * @throws JsonException
     */
    public function testAnAdministratorWithNoMembershipHasNoMembersToList(): void
    {
        $this->authenticateAdminClient($this->client);

        $problem = $this->get(self::MEMBERS);

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
        $this->assertSame('caller-membership-not-found', $problem['type'] ?? null);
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

    /**
     * @param list<string> $roles
     */
    private function seedMember(string $email, string $organizationId, array $roles): void
    {
        $userId = Uuid::generate();
        $entityManager = $this->entityManager();
        $entityManager->persist(UserFixtureFactory::create($userId, $email, 'seed-password', $roles));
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
