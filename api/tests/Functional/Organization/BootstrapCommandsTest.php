<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Organization;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Application\SecondStep;
use Erpify\Iam\Identity\Domain\Email;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Iam\Identity\Infrastructure\Cli\CreateAdministratorCommand;
use Erpify\Iam\Invitation\Application\AcceptanceProof;
use Erpify\Iam\Invitation\Application\AcceptInvitation;
use Erpify\Iam\Invitation\Application\IssuedInvitation;
use Erpify\Iam\Invitation\Application\SendInvitation;
use Erpify\Iam\Invitation\Domain\Exception\InvalidToken;
use Erpify\Organization\Membership\Domain\Entity\Membership;
use Erpify\Organization\Membership\Domain\Repository\MembershipRepository;
use Erpify\Organization\Organization\Infrastructure\Cli\ProvisionOrganizationCommand;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Tenancy\Application\OrganizationScope;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\LosesTheConnectionAtCommit;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\ApplicationTester;

/**
 * Proves the bootstrap sequence end-to-end against REAL Postgres: provisioning the organization then
 * creating the first administrator yields an identity carrying ADMIN, a membership admitting it to that
 * organization, and the "no user without a membership" and "at least one active ADMIN" invariants. Both run through
 * the application, whose events put the organization in context. The commit path matters here (the admin command
 * wraps identity + membership in one transaction), so each test truncates the organization graph before and after
 * instead of running inside a rolled-back transaction.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the commands and what each of them writes
 */
#[CoversClass(ProvisionOrganizationCommand::class)]
#[CoversClass(CreateAdministratorCommand::class)]
final class BootstrapCommandsTest extends KernelTestCase
{
    use LosesTheConnectionAtCommit;
    use ResolvesContainerServices;
    use SeatsAnOrganization;

    private const string TRUNCATE_SQL = 'TRUNCATE iam_invitation, membership, organization, identity_user, audit_log '
        . 'CASCADE';

    private const string ORGANIZATION_NAME = 'ERPify';

    private Connection $connection;

    private EntityManagerInterface $entityManager;

    private Application $application;

    private MembershipRepository $memberships;

    private UserRepository $users;

    #[Override]
    protected function setUp(): void
    {
        $kernel = self::bootKernel();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->entityManager = $entityManager;
        $this->connection = $entityManager->getConnection();

        $this->memberships = $this->service(MembershipRepository::class);
        $this->users = $this->service(UserRepository::class);

        $this->application = new Application($kernel);
        $this->application->setAutoExit(false);
        $this->truncate();
    }

    protected function tearDown(): void
    {
        $this->truncate();
        parent::tearDown();
    }

    public function testBootstrapsTheOrganizationAndFirstAdministrator(): void
    {
        $this->assertSame(Command::SUCCESS, $this->provision(self::ORGANIZATION_NAME)->getStatusCode());
        $this->assertSame(Command::SUCCESS, $this->createAdministrator('admin@erpify.test')->getStatusCode());

        $this->entityManager->clear();

        $admin = $this->users->findByEmail(Email::from('admin@erpify.test'));
        $this->assertInstanceOf(User::class, $admin);
        $adminId = $admin->getId();
        $this->assertNotNull($adminId);

        $standings = $this->memberships->standingsOf($adminId);
        $this->assertCount(1, $standings);
        $organizationId = \array_key_first($standings);
        $this->assertSame([Role::ADMIN], $standings[$organizationId]->roles);

        $this->assertMembershipNamesTheProvisionedOrganization($organizationId);
    }

    public function testAConnectionLostWhileItCommitsIsNotSaidToHaveCreatedNobody(): void
    {
        $this->provision(self::ORGANIZATION_NAME);

        $tester = $this->losingTheConnectionAtTheCommitOf(
            OwnerConnection::beside($this->connection),
            'INSERT ON membership',
            fn (): ApplicationTester => $this->createAdministrator('admin@erpify.test'),
        );

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertStringContainsString('The connection to the database was lost', $tester->getDisplay());
    }

    /** Whoever is a member has nothing left to accept, and the link would answer that they belong already. */
    public function testItEndsTheInvitationTheOrganizationHadPendingForTheAddress(): void
    {
        $this->provision(self::ORGANIZATION_NAME);
        $organizationId = $this->connection->fetchOne('SELECT id FROM organization');
        $this->assertIsString($organizationId);
        $invited = $this->service(OrganizationScope::class)->within(
            $organizationId,
            fn (): IssuedInvitation => $this->service(SendInvitation::class)->invite('admin@erpify.test', Role::VIEWER),
        );

        $tester = $this->createAdministrator('Admin@Erpify.test');

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertStringContainsString('A pending invitation', $tester->getDisplay());
        $this->assertSame([], OwnerConnection::beside($this->connection)->fetchFirstColumn(
            'SELECT id FROM iam_invitation',
        ));
        $this->expectException(InvalidToken::class);
        $this->service(AcceptInvitation::class)->accept(
            $invited->acceptToken,
            AcceptanceProof::ofAccount(static fn (string $id): SecondStep => SecondStep::notRequired($id)),
        );
    }

    /**
     * The grant is recorded in the trail of the organization the administrator belongs to, as an invitation's is.
     */
    public function testTheGrantIsInTheTrailOfTheOrganization(): void
    {
        $organizationId = $this->seatOrganization();
        $this->assertSame(Command::SUCCESS, $this->createAdministrator('admin@erpify.test')->getStatusCode());

        $adminId = $this->users->findByEmail(Email::from('admin@erpify.test'))?->getId();
        $this->assertSame(
            [[
                'actor_type' => 'system',
                'resource_id' => $adminId,
                'organization_id' => $organizationId,
                'metadata' => '{"new_roles": ["ADMIN"], "previous_roles": []}',
            ]],
            OwnerConnection::beside($this->connection)->fetchAllAssociative(
                'SELECT actor_type, resource_id, organization_id, metadata FROM audit_log '
                . "WHERE action = 'USER_ROLES_GRANTED'",
            ),
        );
    }

    public function testWithTwoOrganizationsTheAdministratorIsCreatedInTheOneNamed(): void
    {
        $this->seatOrganization();
        $other = $this->seatOrganization(FixedTenantContext::OTHER_ORGANIZATION_ID);

        $refused = $this->createAdministrator('admin@erpify.test');
        $this->assertNotSame(Command::SUCCESS, $refused->getStatusCode());
        $this->assertStringContainsString('--organization', $refused->getDisplay());
        $this->assertNotInstanceOf(User::class, $this->users->findByEmail(Email::from('admin@erpify.test')));

        $created = $this->createAdministrator('admin@erpify.test', $other);
        $this->assertSame(Command::SUCCESS, $created->getStatusCode(), $created->getDisplay());
        $this->assertSame(
            [$other],
            OwnerConnection::beside($this->connection)->fetchFirstColumn('SELECT organization_id FROM membership'),
        );
    }

    public function testCreatingAnAdministratorWithoutAnOrganizationLeavesNoOrphanUser(): void
    {
        $refused = $this->createAdministrator('orphan@erpify.test');
        $this->assertSame(Command::FAILURE, $refused->getStatusCode());
        $this->assertStringContainsString('organization:provision', $refused->getDisplay());

        $this->entityManager->clear();
        $this->assertNotInstanceOf(User::class, $this->users->findByEmail(Email::from('orphan@erpify.test')));
    }

    /** Whoever has an account can only be invited, and what was tried leaves them as they were. */
    public function testAnAddressThatHasAnAccountIsRefusedAndNothingIsGranted(): void
    {
        $this->seatOrganization();
        $this->assertSame(Command::SUCCESS, $this->createAdministrator('admin@erpify.test')->getStatusCode());

        $refused = $this->createAdministrator('Admin@erpify.test');

        $this->assertSame(Command::FAILURE, $refused->getStatusCode());
        $this->assertStringContainsString('Could not create the administrator', $refused->getDisplay());
        $this->assertSame(1, OwnerConnection::beside($this->connection)->fetchOne('SELECT COUNT(*) FROM membership'));
    }

    public function testRejectsABlankOrganizationName(): void
    {
        $this->assertSame(Command::INVALID, $this->provision('   ')->getStatusCode());
    }

    public function testRejectsAnAdministratorWithAnEmptyPassword(): void
    {
        $tester = new ApplicationTester($this->application);
        $tester->setInputs(['']);

        $tester->run(['command' => 'organization:administrator:create', 'email' => 'no-password@erpify.test']);

        $this->assertSame(Command::INVALID, $tester->getStatusCode());
    }

    private function provision(string $name): ApplicationTester
    {
        $tester = new ApplicationTester($this->application);
        $tester->run(
            ['command' => 'organization:provision', 'name' => $name, '--without-administrator' => true],
            ['interactive' => false],
        );

        return $tester;
    }

    private function createAdministrator(string $email, ?string $organizationId = null): ApplicationTester
    {
        $tester = new ApplicationTester($this->application);
        $tester->run([
            'command' => 'organization:administrator:create',
            'email' => $email,
            'password' => 's3cret-admin-pass',
            ...(null === $organizationId ? [] : ['--organization' => $organizationId]),
        ]);

        return $tester;
    }

    /**
     * The two halves of "the installation has an administrator" live in different aggregates: the `ADMIN` role
     * on `identity_user` (asserted above) and the belonging on `membership`. The second half is asked of the
     * `organization` rows themselves rather than by reading the member list back through the membership
     * repository. That round trip looks like a cross-check and is not one: it asks whether the row already
     * found by `user_id` is also found by the `organization_id` read off that same row, a predicate no
     * behaviour of the two commands can falsify — only a mis-mapped repository could, and this test covers
     * neither the repository nor its mapping.
     *
     * What the commands can get wrong is which organization is committed, and under what name. Measured
     * against a provision that ignores its `name` argument: the member-list round trip stays green, the
     * second assertion below goes red. The count guards the other direction — the administrator bootstrap
     * resolves the organization rather than creating one, so a second row here means it created its own.
     */
    private function assertMembershipNamesTheProvisionedOrganization(string $organizationId): void
    {
        $this->assertSame(
            1,
            $this->organizationCount('SELECT COUNT(*) FROM organization'),
            'the installation must hold the one organization that was provisioned',
        );

        // `id` is a `uuid` column, so the cast compares canonically rather than by string casing.
        $this->assertSame(
            1,
            $this->organizationCount(
                'SELECT COUNT(*) FROM organization WHERE id = CAST(:id AS UUID) AND name = :name',
                ['id' => $organizationId, 'name' => self::ORGANIZATION_NAME],
            ),
            'the membership must name the organization the provision command committed',
        );
    }

    /**
     * @param array<string, string> $parameters
     */
    private function organizationCount(string $sql, array $parameters = []): int
    {
        $count = $this->connection->fetchOne($sql, $parameters);
        \assert(\is_numeric($count));

        return (int) $count;
    }

    private function truncate(): void
    {
        OwnerConnection::beside($this->connection)->executeStatement(self::TRUNCATE_SQL);
    }
}
