<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Organization\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Organization\Membership\Domain\Entity\Membership;
use Erpify\Organization\Organization\Domain\Entity\Organization;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\DataFixtures\UserFixtureFactory;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Functional\AuthenticatesFunctionalRequests;
use Erpify\Tests\Support\Database\OwnerConnection;
use Erpify\Tests\Support\PHPUnit\FreezeSystemClockExtension;
use JsonException;
use Override;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;

/**
 * Drives the organization read surface against real Postgres with TWO organizations in the store. One
 * organization per installation is an operating fact rather than a schema one, so nothing but a seed holding
 * a second organization can show that a read is scoped by the caller's membership: a read that answered with
 * "the installation's organization", or a member list that forgot its `WHERE`, is green over a single one.
 *
 * The seed is dropped before it is written as well as after the test: this suite shares one database with no
 * rollback, and a run killed between the two would otherwise leave three organizations behind for every suite
 * that asks for "the one". Everything it writes is addressed by a known id or by its own email pattern.
 *
 * @internal
 */
trait DrivesTheOrganizationReadSurface
{
    use AuthenticatesFunctionalRequests;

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
        $this->seedMember('orgread-own-3@erpify.test', self::OWN_ORGANIZATION_ID, []);
        $this->seedMember('orgread-other-1@erpify.test', self::OTHER_ORGANIZATION_ID, [Role::ADMIN->value]);
        $entityManager->clear();
    }

    protected function tearDown(): void
    {
        FreezeSystemClockExtension::pin();
        $this->forgetTheSeed();
        parent::tearDown();
    }

    private function signInAsAdministratorOf(string $organizationId): void
    {
        $this->authenticateAs(
            $this->client,
            self::FUNCTIONAL_ADMIN_EMAIL,
            [Role::ADMIN->value],
            $organizationId,
        );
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
        \parse_str((string) \parse_url($link, PHP_URL_QUERY), $query);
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
        $this->rowSecurity()->actingFor($organizationId, static function () use (
            $entityManager,
            $userId,
            $organizationId,
        ): void {
            $entityManager->persist(Membership::grant(Uuid::generate(), $userId, $organizationId));
            $entityManager->flush();
        });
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

        OwnerConnection::beside($connection)->executeStatement(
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

        foreach (['iam_session', 'audit_log'] as $table) {
            OwnerConnection::beside($connection)->executeStatement(
                "DELETE FROM {$table} WHERE organization_id IN (CAST(:own AS UUID), CAST(:other AS UUID))",
                ['own' => self::OWN_ORGANIZATION_ID, 'other' => self::OTHER_ORGANIZATION_ID],
            );
        }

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
