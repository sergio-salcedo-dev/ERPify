<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity\Infrastructure\Persistence\Doctrine;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine\DoctrineActiveAdministratorDirectory;
use Erpify\Organization\Membership\Application\OrganizationAdministrators;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Tests\DataFixtures\UserFixtureFactory;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Proves the guard adapter against REAL Postgres — the `json`→`jsonb` role containment the in-memory double
 * can only approximate. An active administrator is a row whose status is `ACTIVE` and whose `roles` contain
 * `ADMIN`; the query excludes the passed id, so the last active admin never rescues itself, and a SUSPENDED,
 * DEACTIVATED or INVITED admin or an active non-admin never counts. Carrying the role is the second, weaker
 * question — same containment, no status predicate — so the two must not be proven by one fixture.
 *
 * Each test runs inside a rolled-back transaction over a truncated `identity_user`, so the shared dev DB is
 * left untouched.
 *
 *
 * The public-method suppression is measured at 11 against a threshold of 10. Every public method here is
 * one test case; merging two to reach the number would trade the ability to say WHICH case regressed for a
 * metric aimed at production classes doing too much. A rule about a class's responsibilities does not
 * transfer to a class whose responsibility is one assertion per method.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods")
 */
#[CoversClass(DoctrineActiveAdministratorDirectory::class)]
final class DoctrineActiveAdministratorDirectoryTest extends KernelTestCase
{
    use SeatsAnOrganization;

    private const string ADMIN_A = '0190f100-0000-7000-8000-0000000000a1';

    private const string ADMIN_B = '0190f100-0000-7000-8000-0000000000a2';

    private const string SUSPENDED_ADMIN = '0190f100-0000-7000-8000-0000000000a3';

    private const string DEACTIVATED_ADMIN = '0190f100-0000-7000-8000-0000000000a4';

    private const string INVITED_ADMIN = '0190f100-0000-7000-8000-0000000000a6';

    private const string ACTIVE_VIEWER = '0190f100-0000-7000-8000-0000000000a5';

    private const string UNKNOWN_ID = '0190f100-0000-7000-8000-0000000000af';

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private DoctrineActiveAdministratorDirectory $directory;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->entityManager = $entityManager;
        $this->connection = $entityManager->getConnection();
        $this->directory = new DoctrineActiveAdministratorDirectory($this->connection, $this->administrators());
    }

    public function testAnotherActiveAdministratorLetsTheSetSurviveTheRemoval(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $this->seed(self::ADMIN_A, 'admin-a@erpify.test', [Role::ADMIN->value]);
            $this->seed(self::ADMIN_B, 'admin-b@erpify.test', [Role::ADMIN->value]);

            $this->assertTrue($this->directory->survivesRemovalOf(self::ADMIN_A));
        });
    }

    public function testTheSoleActiveAdministratorDoesNotCountItself(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $this->seed(self::ADMIN_A, 'admin-a@erpify.test', [Role::ADMIN->value]);

            // Excluded → nothing remains; not excluded → it is the surviving admin.
            $this->assertFalse($this->directory->survivesRemovalOf(self::ADMIN_A));
            $this->assertTrue($this->directory->survivesRemovalOf(self::UNKNOWN_ID));
        });
    }

    public function testAnAdministratorOfAnotherOrganizationKeepsNothingAlive(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $this->seed(self::ADMIN_A, 'admin-a@erpify.test', [Role::ADMIN->value]);
            $this->seed(
                self::ADMIN_B,
                'admin-b@erpify.test',
                [Role::ADMIN->value],
                organizationId: FixedTenantContext::OTHER_ORGANIZATION_ID,
            );

            $this->assertFalse($this->directory->survivesRemovalOf(self::ADMIN_A));
        });
    }

    public function testANonActiveAdministratorDoesNotCount(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $this->seed(self::ADMIN_A, 'admin-a@erpify.test', [Role::ADMIN->value]);
            $this->seed(self::SUSPENDED_ADMIN, 'suspended-admin@erpify.test', [Role::ADMIN->value], 'SUSPENDED');
            $this->seed(self::DEACTIVATED_ADMIN, 'deactivated-admin@erpify.test', [Role::ADMIN->value], 'DEACTIVATED');
            // An INVITED admin holds the role but has never activated, so it must not rescue the last ACTIVE
            // admin any more than a SUSPENDED or DEACTIVATED one does — the guard filters on `status = ACTIVE`.
            $this->seed(self::INVITED_ADMIN, 'invited-admin@erpify.test', [Role::ADMIN->value], 'INVITED');

            $this->assertFalse($this->directory->survivesRemovalOf(self::ADMIN_A));
        });
    }

    public function testAnActiveNonAdministratorDoesNotCount(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $this->seed(self::ADMIN_A, 'admin-a@erpify.test', [Role::ADMIN->value]);
            $this->seed(self::ACTIVE_VIEWER, 'viewer@erpify.test', [Role::VIEWER->value]);

            $this->assertFalse($this->directory->survivesRemovalOf(self::ADMIN_A));
        });
    }

    public function testOnlyWhoAdministersThisOrganizationNowIsIncluded(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $this->seed(self::ADMIN_A, 'admin-a@erpify.test', [Role::ADMIN->value]);
            $this->seed(self::SUSPENDED_ADMIN, 'suspended-admin@erpify.test', [Role::ADMIN->value], 'SUSPENDED');
            $this->seed(self::DEACTIVATED_ADMIN, 'deactivated-admin@erpify.test', [Role::ADMIN->value], 'DEACTIVATED');
            $this->seed(self::ACTIVE_VIEWER, 'viewer@erpify.test', [Role::VIEWER->value]);
            $this->seed(
                self::ADMIN_B,
                'admin-b@erpify.test',
                [Role::ADMIN->value],
                organizationId: FixedTenantContext::OTHER_ORGANIZATION_ID,
            );

            $this->assertTrue($this->directory->includes(self::ADMIN_A));
            $this->assertTrue($this->directory->includes(\strtoupper(self::ADMIN_A)));

            $others = [
                self::SUSPENDED_ADMIN,
                self::DEACTIVATED_ADMIN,
                self::ACTIVE_VIEWER,
                self::ADMIN_B,
                self::UNKNOWN_ID,
            ];

            foreach ($others as $id) {
                $this->assertFalse($this->directory->includes($id), $id);
            }
        });
    }

    public function testAnIdentityOutsideTheActiveAdminSetIsRemovedFromNothing(): void
    {
        $this->inRolledBackTransaction(function (): void {
            // Not one ACTIVE administrator exists here: the sole identity carrying the role is SUSPENDED.
            // Excluding an id the set never held leaves the set exactly as it was, so the answer cannot turn
            // on how many administrators there are — otherwise suspending a viewer is refused for a rule the
            // viewer is no part of, and the refusal names an invariant their change never touched.
            $this->seed(self::SUSPENDED_ADMIN, 'suspended-admin@erpify.test', [Role::ADMIN->value], 'SUSPENDED');
            $this->seed(self::ACTIVE_VIEWER, 'viewer@erpify.test', [Role::VIEWER->value]);

            $this->assertTrue($this->directory->survivesRemovalOf(self::ACTIVE_VIEWER));
            $this->assertTrue($this->directory->survivesRemovalOf(self::UNKNOWN_ID));
        });
    }

    public function testTheSoleActiveAdministratorIsRecognisedAsAMemberUnderAnyUuidCasing(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $this->seed(self::ADMIN_A, 'admin-a@erpify.test', [Role::ADMIN->value]);

            // Postgres renders `id` canonically lower-cased while the caller passes whatever its route
            // carried, and membership of the set is now what decides between refusing and permitting: a
            // case-sensitive reading would take the sole administrator for an outsider and drain the set.
            $this->assertFalse($this->directory->survivesRemovalOf(\strtoupper(self::ADMIN_A)));
        });
    }

    /**
     * The mode is what this can say from one connection: `NO KEY UPDATE` is held on the organization, and a foreign key
     * check still gets through. That a second process waits for it is measured with two of them.
     */
    public function testTakingTheLockHoldsTheOrganizationInContext(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $before = $this->rowLocksHeldOnTheOrganization();

            $this->directory->lockAdministration();

            $this->assertGreaterThan($before, $this->rowLocksHeldOnTheOrganization());
        });
    }

    public function testCarryingTheAdministratorRoleIsIndependentOfStatus(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $this->seed(self::ADMIN_A, 'admin-a@erpify.test', [Role::ADMIN->value]);
            $this->seed(self::SUSPENDED_ADMIN, 'suspended-admin@erpify.test', [Role::ADMIN->value], 'SUSPENDED');
            $this->seed(self::INVITED_ADMIN, 'invited-admin@erpify.test', [Role::ADMIN->value], 'INVITED');
            $this->seed(self::ACTIVE_VIEWER, 'viewer@erpify.test', [Role::VIEWER->value]);

            // The erasure refusal asks about the role, not the activity: suspending or never activating an
            // administrator must not become a way to erase them without recording the demotion first.
            $this->assertTrue($this->directory->holdsAdministratorRole(self::ADMIN_A));
            $this->assertTrue($this->directory->holdsAdministratorRole(self::SUSPENDED_ADMIN));
            $this->assertTrue($this->directory->holdsAdministratorRole(self::INVITED_ADMIN));

            $this->assertFalse($this->directory->holdsAdministratorRole(self::ACTIVE_VIEWER));
            $this->assertFalse($this->directory->holdsAdministratorRole(self::UNKNOWN_ID));
        });
    }

    public function testAnAdministratorOfAnotherOrganizationCarriesTheRole(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $this->seed(
                self::ADMIN_B,
                'admin-b@erpify.test',
                [Role::ADMIN->value],
                organizationId: FixedTenantContext::OTHER_ORGANIZATION_ID,
            );

            $this->assertTrue($this->directory->holdsAdministratorRole(self::ADMIN_B));
        });
    }

    /**
     * What an erasure interrupted between the two contexts leaves behind: a membership with the role and no account.
     * Counting the memberships alone would take it for an administrator who stays.
     */
    public function testAnAdministratorMembershipWhoseIdentityIsGoneCannotKeepTheSetAlive(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $this->seed(self::ADMIN_A, 'admin-a@erpify.test', [Role::ADMIN->value]);
            $this->seatMember(self::UNKNOWN_ID, roleValues: [Role::ADMIN->value]);

            $this->assertFalse($this->directory->survivesRemovalOf(self::ADMIN_A));
        });
    }

    public function testCarryingTheAdministratorRoleIsMatchedUnderAnyUuidCasing(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $this->seed(self::ADMIN_A, 'admin-a@erpify.test', [Role::ADMIN->value]);

            // `id` is a `uuid` column, so the cast compares canonically — an upper-cased id must not slip past
            // the refusal the way a naive string `=` would let it.
            $this->assertTrue($this->directory->holdsAdministratorRole(\strtoupper(self::ADMIN_A)));
        });
    }

    private function rowLocksHeldOnTheOrganization(): int
    {
        $locks = $this->connection->fetchOne(
            <<<'SQL'
                SELECT count(*)
                FROM pg_locks
                WHERE relation = 'organization'::regclass
                  AND mode = 'RowShareLock'
                  AND pid = pg_backend_pid()
                SQL,
        );

        return \is_numeric($locks) ? (int) $locks : 0;
    }

    /**
     * @param list<string> $roleValues
     */
    private function seed(
        string $id,
        string $email,
        array $roleValues,
        string $status = 'ACTIVE',
        string $organizationId = FixedTenantContext::ORGANIZATION_ID,
    ): void {
        // Suspended is what an organization makes of a member; the other states are the account's own.
        $suspended = 'SUSPENDED' === $status;
        $this->entityManager->persist(
            UserFixtureFactory::create($id, $email, 'seed-password', $suspended ? 'ACTIVE' : $status),
        );
        $this->entityManager->flush();
        $this->seatMember($id, $organizationId, $roleValues, $suspended ? 'SUSPENDED' : 'ACTIVE');
    }

    private function administrators(): OrganizationAdministrators
    {
        $administrators = self::getContainer()->get(OrganizationAdministrators::class);
        $this->assertInstanceOf(OrganizationAdministrators::class, $administrators);

        return $administrators;
    }

    private function inRolledBackTransaction(callable $testBody): void
    {
        $this->connection->beginTransaction();

        try {
            OwnerConnection::beside($this->connection)->executeStatement(
                'TRUNCATE identity_user, membership, organization CASCADE',
            );
            $this->enterOrganization();
            $this->seatOrganization(FixedTenantContext::OTHER_ORGANIZATION_ID);
            $testBody();
        } finally {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
        }
    }
}
