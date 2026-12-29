<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional;

use DateInterval;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Domain\Email;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Iam\Identity\Infrastructure\Security\SecurityUser;
use Erpify\Iam\Session\Domain\Entity\Session;
use Erpify\Iam\Session\Domain\Repository\SessionRepository;
use Erpify\Iam\Session\Domain\SessionId;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Tests\DataFixtures\UserFixtureFactory;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Support\Database\OwnerConnection;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Uid\Uuid;

/**
 * Seats an authenticated session on a functional test client so its requests clear the default-deny firewall.
 * WebTestCase tests build their own data and never load the Alice fixture, so this ensures a dedicated user
 * exists and logs it in via `loginUser` — no HTTP round trip and no password verification. The default user
 * carries `AUDIT_READER` (the audit read routes) and `MANAGER` (the business tier granting bank
 * read/write/delete), so every permission-gated route these tests exercise is reachable;
 * {@see authenticateAdminClient} seats a separate `ADMIN` for the opt-out identity-console read routes.
 *
 * The lookup-then-create is idempotent because this suite manages its own isolation (manual TRUNCATE, no DAMA
 * rollback), so the `identity_user` row survives between tests — creating it once and reusing it keeps a second
 * `setUp` from colliding on the unique email. A stored row missing either role is replaced, so a user left
 * under-privileged never turns a gated route into a phantom 403.
 */
trait AuthenticatesFunctionalRequests
{
    use SeatsAnOrganization;

    private const string FUNCTIONAL_USER_EMAIL = 'functional@erpify.test';

    private const string FUNCTIONAL_ADMIN_EMAIL = 'functional-admin@erpify.test';

    private const string FUNCTIONAL_SESSION_BAG_KEY = 'iamSessionId';

    /**
     * The organization the minted session is admitted under, and its user a member of: both name its row, which is
     * seated with them.
     */
    private const string FUNCTIONAL_ORGANIZATION_ID = FixedTenantContext::ORGANIZATION_ID;

    /**
     * Role sets of the administrators {@see demoteEveryAdministrator} parked, keyed by id.
     *
     * @var array<string, string>
     */
    private array $parkedAdministratorRoles = [];

    private ?string $seatedSessionId = null;

    private function authenticateClient(KernelBrowser $client): void
    {
        $this->authenticateAs($client, self::FUNCTIONAL_USER_EMAIL, [Role::AUDIT_READER->value, Role::MANAGER->value]);
    }

    /**
     * Empties the active-administrator pool so the caller can seat a known sole administrator and exercise the
     * "keep ≥1 active ADMIN" guard. Roles are parked and put back by {@see restoreParkedAdministrators}, which
     * every caller MUST invoke in `tearDown`: this suite shares one database with no DAMA rollback, several
     * other classes seed their own ADMIN rows, and an unrestored wipe would make the suite order-dependent.
     *
     * Demoting rather than deleting is what keeps this reversible — the rows, their ids and anything
     * referencing them survive, so only the one column this needs to change is touched.
     */
    private function demoteEveryAdministrator(): void
    {
        $connection = $this->functionalConnection();

        $administrators = $connection->fetchAllAssociative(
            'SELECT id, roles FROM identity_user WHERE roles::jsonb @> \'["ADMIN"]\'::jsonb',
        );

        foreach ($administrators as $administrator) {
            self::assertArrayHasKey('id', $administrator);
            self::assertArrayHasKey('roles', $administrator);
            $id = $administrator['id'];
            $roles = $administrator['roles'];
            self::assertIsString($id);
            self::assertIsString($roles);
            $this->parkedAdministratorRoles[$id] = $roles;
        }

        $connection->executeStatement(
            'UPDATE identity_user SET roles = \'["VIEWER"]\' WHERE roles::jsonb @> \'["ADMIN"]\'::jsonb',
        );
    }

    private function restoreParkedAdministrators(): void
    {
        $connection = $this->functionalConnection();

        foreach ($this->parkedAdministratorRoles as $id => $roles) {
            $connection->executeStatement(
                'UPDATE identity_user SET roles = CAST(:roles AS json) WHERE id = CAST(:id AS uuid)',
                ['roles' => $roles, 'id' => $id],
            );
        }

        $this->parkedAdministratorRoles = [];
    }

    private function functionalConnection(): Connection
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager->getConnection();
    }

    /**
     * Seats an ADMIN session — the only tier that reaches the opt-out identity-console read routes, which no
     * generic business tier can read. A distinct user from {@see authenticateClient} so neither masks the
     * other's authorization surface.
     */
    private function authenticateAdminClient(KernelBrowser $client): void
    {
        $this->authenticateAs($client, self::FUNCTIONAL_ADMIN_EMAIL, [Role::ADMIN->value]);
    }

    /**
     * Ensures a user with exactly the required roles exists and logs it in via `loginUser` (no HTTP round
     * trip, no password verification). The User aggregate has no role mutator by design, so a stored row
     * missing any required role — which would turn a gated route into a phantom 403 — or no longer `ACTIVE` is
     * dropped and recreated rather than reused.
     *
     * @param list<string> $roleValues the roles the seated user must carry
     */
    private function authenticateAs(
        KernelBrowser $client,
        string $email,
        array $roleValues,
        string $organizationId = self::FUNCTIONAL_ORGANIZATION_ID,
    ): void {
        $container = static::getContainer();

        $users = $container->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $users);

        $entityManager = $container->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        $user = $users->findByEmail(Email::from($email));

        // A row left SUSPENDED by a run killed before its tearDown would otherwise be reused for ever, and every
        // later test seated on it would start from an identity that is not in the active-admin pool.
        if (null !== $user && (!$user->isActive() || !$this->carriesAllRoles($user, $roleValues))) {
            $entityManager->remove($user);
            $entityManager->flush();
            $user = null;
        }

        if (null === $user) {
            $user = UserFixtureFactory::create(Uuid::v7()->toRfc4122(), $email, 'functional-password', $roleValues);
            $entityManager->persist($user);
            $entityManager->flush();
        }

        $client->loginUser(new SecurityUser($user), 'main');
        $this->seatRegistrySession(
            $client,
            $user->getId() ?? throw new RuntimeException('Functional user has no id.'),
            $organizationId,
        );
    }

    /**
     * Seats a fresh session from the identity row AS STORED, for a test that rewrote that row out-of-band and
     * needs the caller to stay admitted. The firewall compares the identity it reloads with the copy the session
     * carries — credential, roles and lifecycle status — and drops the token on any difference, so a row changed
     * beneath a live session signs that session out on its next request.
     */
    private function reseatSessionFromStoredIdentity(KernelBrowser $client, string $userId): void
    {
        $container = static::getContainer();

        $entityManager = $container->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        // The row was rewritten by SQL, which the identity map never sees.
        $entityManager->clear();

        $users = $container->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $users);

        $user = $users->findById($userId) ?? throw new RuntimeException('The identity to reseat no longer exists.');

        $client->loginUser(new SecurityUser($user), 'main');
        $this->seatRegistrySession($client, $userId);
    }

    /**
     * @param list<string> $roleValues
     */
    private function carriesAllRoles(User $user, array $roleValues): bool
    {
        return \array_all(
            $roleValues,
            static fn (string $roleValue): bool => \in_array(Role::from($roleValue), $user->roles(), true),
        );
    }

    /**
     * The Session Admission Gate requires a live registry session for every authenticated request; mint one for
     * the functional user and stash its correlation in the session the login seated the token in — the same
     * coupling real login's minting writes.
     */
    private function seatRegistrySession(
        KernelBrowser $client,
        string $userId,
        string $organizationId = self::FUNCTIONAL_ORGANIZATION_ID,
    ): void {
        $container = static::getContainer();
        $sessions = $container->get(SessionRepository::class);
        self::assertInstanceOf(SessionRepository::class, $sessions);

        // The window comes off the clock the admission gate reads, never a bare `new DateTimeImmutable()`.
        // Seating a session by one clock and admitting it by another makes every authenticated functional
        // test in the tree depend on the two agreeing — and this is the single seed they all come through,
        // so when they disagree the whole functional lane answers 401 at once.
        $clock = $container->get(Clock::class);
        self::assertInstanceOf(Clock::class, $clock);

        $this->seatMember($userId, $organizationId);

        $sessionId = SessionId::generate();
        $session = Session::start(
            $sessionId->toString(),
            $userId,
            $organizationId,
            'Functional test client',
            '127.0.0.1',
            $clock->now()->add(new DateInterval('P1D')),
        );
        $session->pullDomainEvents();

        $sessions->save($session);
        $this->seatedSessionId = $sessionId->toString();

        $httpSession = $client->getSession();

        if ($httpSession instanceof \Symfony\Component\HttpFoundation\Session\SessionInterface) {
            $httpSession->set(self::FUNCTIONAL_SESSION_BAG_KEY, $sessionId->toString());
            $httpSession->save();
        }
    }

    /**
     * What became of the session the client was last seated with, told apart from one a request minted in its place.
     */
    private function statusOfTheSeatedSession(): mixed
    {
        return OwnerConnection::beside($this->functionalConnection())->fetchOne(
            'SELECT status FROM iam_session WHERE id = CAST(:id AS uuid)',
            ['id' => $this->seatedSessionId],
        );
    }
}
