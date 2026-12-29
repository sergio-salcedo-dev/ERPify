<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity\Infrastructure\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Infrastructure\Controller\UserPatchStatusController;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Tests\DataFixtures\UserFixtureFactory;
use Erpify\Tests\Functional\AuthenticatesFunctionalRequests;
use Erpify\Tests\Support\Database\OwnerConnection;
use JsonException;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * End-to-end wire-gate for `PATCH /api/v1/backoffice/users/{id}/status` on the real, wired container. It
 * proves the endpoint autowires — the production `DoctrineActiveAdministratorDirectory` binds, so the
 * last-active-admin guard answers a real `409` (not an autowiring failure), the shape only the in-memory
 * double can otherwise reach — and that an ADMIN suspends a non-admin (200 with the new status) while a
 * non-admin is refused (403).
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(UserPatchStatusController::class)]
final class UserPatchStatusFunctionalTest extends WebTestCase
{
    use AuthenticatesFunctionalRequests;

    private const string ENDPOINT = '/api/v1/backoffice/users';

    private const string TARGET_ID = '0190f200-0000-7000-8000-0000000000b1';

    private const string TARGET_EMAIL = 'change-status-target@erpify.test';

    private KernelBrowser $client;

    private ?string $closedActorId = null;

    #[Override]
    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    protected function tearDown(): void
    {
        $this->reopenTheActorsAccount();
        $this->resetTarget();
        $this->restoreParkedAdministrators();
        parent::tearDown();
    }

    /**
     * @throws JsonException
     */
    public function testAnAdminSuspendsANonAdminTargetAndGetsTheNewStatus(): void
    {
        $this->resetTarget();
        $this->persistTarget();
        // Seats functional-admin (ACTIVE ADMIN), so an active administrator other than the VIEWER target
        // survives the transition and the guard passes.
        $this->authenticateAdminClient($this->client);

        $data = $this->patchStatus(self::TARGET_ID, 'SUSPENDED', expectedStatusCode: 200);

        $this->assertSame(
            [
                'id', 'email', 'status', 'roles', 'createdAt', 'updatedAt',
                'hasAvatar', 'secondFactorEnabled', 'secondFactorLocked',
            ],
            \array_keys($data),
        );
        $this->assertSame(self::TARGET_ID, $this->node($data, 'id'));
        $this->assertSame(self::TARGET_EMAIL, $this->node($data, 'email'));
        $this->assertSame('SUSPENDED', $this->node($data, 'status'));
    }

    /**
     * @param array<string, mixed> $data
     */
    private function node(array $data, string $key): mixed
    {
        $this->assertArrayHasKey($key, $data);

        return $data[$key];
    }

    public function testAnAdministratorCannotChangeTheStatusOfTheirOwnIdentity(): void
    {
        // Other administrators may well exist here; the refusal does not depend on the last-admin guard, it
        // precedes it.
        $this->authenticateAdminClient($this->client);
        $actorId = $this->functionalAdministratorId();

        $this->client->request(
            Request::METHOD_PATCH,
            self::ENDPOINT . '/' . $actorId . '/status',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            content: '{"status":"SUSPENDED","currentPassword":"functional-password"}',
        );

        self::assertResponseStatusCodeSame(409);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        $this->assertSame('self-status-change-forbidden', $this->problemType());
        $this->assertSame('ACTIVE', $this->statusOf($actorId));
    }

    public function testSuspendingTheLastActiveAdministratorIsARealConflictWithoutMutating(): void
    {
        // Clear every administrator, seat the actor, seed one ADMIN target and take the actor out of the pool:
        // the target is now the SOLE active administrator, so the production directory adapter — not a test
        // double — answers 409 when it is the target.
        $this->demoteEveryAdministrator();
        $this->authenticateAdminClient($this->client);
        $actorId = $this->soleActiveAdministratorId();
        $this->resetTarget();
        $this->persistTarget([Role::ADMIN->value]);
        $this->closeTheActorsAccountBeneathItsSession($actorId);
        $this->assertSame(self::TARGET_ID, $this->soleActiveAdministratorId());

        $this->client->request(
            Request::METHOD_PATCH,
            self::ENDPOINT . '/' . self::TARGET_ID . '/status',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            content: '{"status":"DEACTIVATED","currentPassword":"functional-password"}',
        );

        self::assertResponseStatusCodeSame(409);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        $this->assertSame('last-active-administrator-protected', $this->problemType());
        // The guard runs before the aggregate mutates: the lone admin stays ACTIVE.
        $this->assertSame('ACTIVE', $this->statusOf(self::TARGET_ID));
    }

    public function testAWrongCurrentPasswordIsRefusedAndTheStatusStaysActive(): void
    {
        $this->resetTarget();
        $this->persistTarget();
        $this->authenticateAdminClient($this->client);

        $this->client->request(
            Request::METHOD_PATCH,
            self::ENDPOINT . '/' . self::TARGET_ID . '/status',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            content: '{"status":"SUSPENDED","currentPassword":"not-the-current-password"}',
        );

        self::assertResponseStatusCodeSame(403);
        self::assertResponseHeaderSame('Content-Type', 'application/problem+json');
        $this->assertSame('invalid-current-password', $this->problemType());
        // The proof precedes the write: a stolen session that does not know the password suspends nobody.
        $this->assertSame('ACTIVE', $this->statusOf(self::TARGET_ID));
    }

    public function testAMissingCurrentPasswordIsAValidationFailureNotATransition(): void
    {
        $this->resetTarget();
        $this->persistTarget();
        $this->authenticateAdminClient($this->client);

        $this->client->request(
            Request::METHOD_PATCH,
            self::ENDPOINT . '/' . self::TARGET_ID . '/status',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            content: '{"status":"SUSPENDED"}',
        );

        self::assertResponseStatusCodeSame(422);
        $this->assertSame('validation-failed', $this->problemType());
        $this->assertSame('ACTIVE', $this->statusOf(self::TARGET_ID));
    }

    public function testANonAdminIsForbidden(): void
    {
        $this->resetTarget();
        $this->persistTarget();
        // functional (MANAGER + AUDIT_READER) holds no users.changeStatus — users opts out of tier auto-grant.
        $this->authenticateClient($this->client);

        $this->client->request(
            Request::METHOD_PATCH,
            self::ENDPOINT . '/' . self::TARGET_ID . '/status',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            content: '{"status":"SUSPENDED","currentPassword":"functional-password"}',
        );

        self::assertResponseStatusCodeSame(403);
    }

    /**
     * @throws JsonException
     *
     * @return array<string, mixed>
     */
    private function patchStatus(string $id, string $status, int $expectedStatusCode): array
    {
        $this->client->request(
            Request::METHOD_PATCH,
            self::ENDPOINT . '/' . $id . '/status',
            server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
            content: \sprintf('{"status":"%s","currentPassword":"functional-password"}', $status),
        );

        self::assertResponseStatusCodeSame($expectedStatusCode);

        $decoded = \json_decode(
            (string) $this->client->getResponse()->getContent(),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $this->assertIsArray($decoded);
        $this->assertArrayHasKey('data', $decoded);
        $this->assertIsArray($decoded['data']);

        /** @phpstan-var array<string, mixed> */
        return $decoded['data'];
    }

    private function resetTarget(): void
    {
        $this->entityManager()->getConnection()->executeStatement(
            'DELETE FROM identity_user WHERE email = :email',
            ['email' => self::TARGET_EMAIL],
        );
    }

    /**
     * @param list<string> $roles
     */
    private function persistTarget(array $roles = [Role::VIEWER->value]): void
    {
        $entityManager = $this->entityManager();
        $entityManager->persist(
            UserFixtureFactory::create(self::TARGET_ID, self::TARGET_EMAIL, 'target-password'),
        );
        $entityManager->flush();
        $entityManager->clear();
        $this->seatMember(self::TARGET_ID, roleValues: $roles);
    }

    /**
     * Asserts there is exactly ONE active administrator and returns it — a `fetchOne` alone would return the
     * first of several and let a "sole administrator" premise pass over a pool that is not empty.
     */
    private function soleActiveAdministratorId(): string
    {
        $ids = OwnerConnection::beside($this->entityManager()->getConnection())->fetchFirstColumn(
            "SELECT user_id FROM membership JOIN identity_user u ON u.id = user_id AND u.status = 'ACTIVE' "
            . "WHERE membership.status = 'ACTIVE' AND roles::jsonb @> '[\"ADMIN\"]'::jsonb",
        );
        $this->assertCount(1, $ids);
        $id = $ids[0];
        $this->assertIsString($id);

        return $id;
    }

    /**
     * Takes the seated administrator out of the active-admin pool and re-seats its session from the closed
     * account, so the actor stays admitted while no longer counting as an active administrator — the only
     * sequential shape in which another administrator can be the last one, since an actor may not target itself.
     * The re-seat is required: the firewall drops a session whose copy of the identity differs from the stored
     * one, status included. The shape the guard exists for, two administrators acting on each other
     * concurrently, cannot be driven over sequential HTTP.
     */
    private function closeTheActorsAccountBeneathItsSession(string $actorId): void
    {
        $this->entityManager()->getConnection()->executeStatement(
            "UPDATE identity_user SET status = 'DEACTIVATED' WHERE id = CAST(:id AS uuid)",
            ['id' => $actorId],
        );
        $this->closedActorId = $actorId;
        $this->reseatSessionFromStoredIdentity($this->client, $actorId);
    }

    private function reopenTheActorsAccount(): void
    {
        if (null === $this->closedActorId) {
            return;
        }

        $this->entityManager()->getConnection()->executeStatement(
            "UPDATE identity_user SET status = 'ACTIVE' WHERE id = CAST(:id AS uuid)",
            ['id' => $this->closedActorId],
        );
        $this->closedActorId = null;
    }

    private function functionalAdministratorId(): string
    {
        $id = $this->entityManager()->getConnection()->fetchOne(
            'SELECT id FROM identity_user WHERE email = :email',
            ['email' => self::FUNCTIONAL_ADMIN_EMAIL],
        );
        $this->assertIsString($id);

        return $id;
    }

    /**
     * @throws JsonException
     */
    private function problemType(): string
    {
        $decoded = \json_decode(
            (string) $this->client->getResponse()->getContent(),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $this->assertIsArray($decoded);
        $this->assertArrayHasKey('type', $decoded);
        $this->assertIsString($decoded['type']);

        return $decoded['type'];
    }

    private function statusOf(string $id): string
    {
        $status = $this->entityManager()->getConnection()->fetchOne(
            'SELECT status FROM identity_user WHERE id = CAST(:id AS uuid)',
            ['id' => $id],
        );
        $this->assertIsString($status);

        return $status;
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }
}
