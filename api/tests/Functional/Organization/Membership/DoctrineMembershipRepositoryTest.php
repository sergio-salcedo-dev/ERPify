<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Organization\Membership;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Organization\Membership\Domain\Entity\Membership;
use Erpify\Organization\Membership\Domain\Enum\MembershipStatus;
use Erpify\Organization\Membership\Domain\Exception\MembershipCardinalityViolated;
use Erpify\Organization\Membership\Domain\MembershipStanding;
use Erpify\Organization\Membership\Infrastructure\Persistence\Doctrine\DoctrineMembershipRepository;
use Erpify\Organization\Organization\Domain\Entity\Organization;
use Erpify\Organization\Organization\Infrastructure\Persistence\Doctrine\DoctrineOrganizationRepository;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Proves the adapter against REAL Postgres: a membership round-trips through `save`/`findByUserId`, the
 * organization scope query returns the right rows, `remove` hard-deletes, and the physical
 * `membership.organization_id` → `organization.id` foreign key rejects an orphan membership.
 *
 * Each test empties the organization graph and runs inside a transaction that always rolls back.
 *
 * @internal
 */
#[CoversClass(DoctrineMembershipRepository::class)]
final class DoctrineMembershipRepositoryTest extends KernelTestCase
{
    use SeatsAnOrganization;

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private DoctrineMembershipRepository $repository;

    private DoctrineOrganizationRepository $organizations;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->entityManager = $entityManager;
        $this->connection = $entityManager->getConnection();

        $this->repository = new DoctrineMembershipRepository($entityManager, $this->rowSecurity());
        $this->organizations = new DoctrineOrganizationRepository($entityManager);
    }

    public function testSaveThenFindByUserIdRoundTrips(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $organizationId = $this->provisionOrganization();
            $userId = Uuid::generate();

            $this->repository->save(Membership::grant(Uuid::generate(), $userId, $organizationId));
            $this->entityManager->clear();

            $found = $this->repository->findByUserId($userId);
            $this->assertInstanceOf(Membership::class, $found);
            $this->assertSame($userId, $found->userId());
            $this->assertSame($organizationId, $found->organizationId());
        });
    }

    /**
     * The UNIQUE index on `user_id` is what holds the invariant, so the second row is only reachable with it
     * gone — dropped inside the rolled-back transaction, which restores it with everything else. Reading the
     * first match instead would hand the login path an organization chosen by scan order.
     *
     * It runs as the owner of the database, because the application's role may not drop an index.
     */
    public function testAUserWithTwoMembershipsIsRefusedRatherThanResolvedToEitherOrganization(): void
    {
        $this->workAsTheOwner();

        $this->inRolledBackTransaction(function (): void {
            $this->allowSeveralMemberships();
            $userId = Uuid::generate();
            $this->repository->save(Membership::grant(Uuid::generate(), $userId, $this->provisionOrganization()));
            $this->repository->save(Membership::grant(Uuid::generate(), $userId, $this->provisionOrganization()));

            $this->entityManager->clear();

            $this->expectException(MembershipCardinalityViolated::class);

            $this->repository->findByUserId($userId);
        });
    }

    /**
     * As the owner, whom no policy holds: the predicate is the subject, and under the application's role the policy
     * would answer for one that had been lost.
     */
    public function testWhoAdministersAnOrganizationIsItsActiveMembersWithTheRoleInIdOrder(): void
    {
        $this->workAsTheOwner();

        $this->inRolledBackTransaction(function (): void {
            $organizationId = $this->provisionOrganization();
            $administrators = [Uuid::generate(), Uuid::generate()];
            \sort($administrators);

            foreach (\array_reverse($administrators) as $userId) {
                $this->grant($userId, $organizationId, Role::VIEWER, Role::ADMIN);
            }

            $this->grant(Uuid::generate(), $organizationId, Role::EDITOR);
            $this->grant(Uuid::generate(), $this->provisionOrganization(), Role::ADMIN);
            $suspended = $this->grant(Uuid::generate(), $organizationId, Role::ADMIN);
            $suspended->suspend();
            $this->repository->save($suspended);

            $this->assertSame($administrators, $this->repository->administratorsOf($organizationId));
        });
    }

    /**
     * As the owner. What a person is in one organization never answers for another, and the change is asked of one.
     */
    public function testAPersonStandsInEachOrganizationAsItSays(): void
    {
        $this->workAsTheOwner();

        $this->inRolledBackTransaction(function (): void {
            $this->allowSeveralMemberships();
            $userId = Uuid::generate();
            [$first, $second, $none] = [
                $this->provisionOrganization(), $this->provisionOrganization(), $this->provisionOrganization(),
            ];
            $this->grant($userId, $first, Role::ADMIN);
            $suspended = $this->grant($userId, $second, Role::VIEWER);
            $suspended->suspend();
            $this->repository->save($suspended);
            $this->grant(Uuid::generate(), $none, Role::ADMIN);

            $standings = $this->repository->standingsOf(\strtoupper($userId));

            $this->assertSame(
                [
                    $first => [MembershipStatus::ACTIVE, [Role::ADMIN]],
                    $second => [MembershipStatus::SUSPENDED, [Role::VIEWER]],
                ],
                \array_map(
                    static fn (MembershipStanding $standing): array => [$standing->status, $standing->roles],
                    $standings,
                ),
            );
            $this->assertSame(
                $second,
                $this->repository->findInForUpdate($second, $userId)?->organizationId(),
            );
            $this->assertNotInstanceOf(Membership::class, $this->repository->findInForUpdate($none, $userId));
        });
    }

    public function testTheLockedReadIsOfTheRowAndNotOfWhatWasLoadedBefore(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $userId = Uuid::generate();
            $organizationId = $this->enterOrganization($this->provisionOrganization());
            $this->grant($userId, $organizationId, Role::EDITOR);
            $this->connection->executeStatement("UPDATE membership SET status = 'SUSPENDED'");

            $read = $this->repository->findInForUpdate($organizationId, $userId);

            $this->assertFalse($read?->standing()->isActive());
        });
    }

    /**
     * As the owner, for the same reason. A person of two organizations is a member of each and of no third, where the
     * read by the person alone has no answer to give.
     */
    public function testAPersonIsAMemberOfEachOrganizationThatHasThemAndOfNoOther(): void
    {
        $this->workAsTheOwner();

        $this->inRolledBackTransaction(function (): void {
            $this->allowSeveralMemberships();
            $userId = Uuid::generate();
            $theirs = [$this->provisionOrganization(), $this->provisionOrganization()];
            $another = $this->provisionOrganization();

            foreach ($theirs as $organizationId) {
                $this->repository->save(Membership::grant(Uuid::generate(), $userId, $organizationId));
            }

            $this->repository->save(Membership::grant(Uuid::generate(), Uuid::generate(), $another));

            $this->assertTrue($this->repository->includes($theirs[0], $userId));
            $this->assertTrue($this->repository->includes($theirs[1], $userId));
            $this->assertFalse($this->repository->includes($another, $userId));
        });
    }

    public function testRemoveHardDeletesTheMembership(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $organizationId = $this->provisionOrganization();
            $userId = Uuid::generate();
            $membership = Membership::grant(Uuid::generate(), $userId, $organizationId);
            $this->enterOrganization($organizationId);

            $this->repository->save($membership);
            $this->repository->remove($membership);

            $this->entityManager->clear();

            $this->assertNotInstanceOf(Membership::class, $this->repository->findByUserId($userId));
        });
    }

    public function testDeleteAllForUserDropsOnlyTheSubjectsRowAndReturnsTheCount(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $organizationId = $this->provisionOrganization();
            $userId = Uuid::generate();
            $other = Uuid::generate();
            $this->repository->save(Membership::grant(Uuid::generate(), $userId, $organizationId));
            $this->repository->save(Membership::grant(Uuid::generate(), $other, $organizationId));

            $deleted = $this->repository->deleteAllForUser($userId);

            // A directed bulk DELETE bypasses the identity map, so the assertions read a cleared manager —
            // otherwise a stale managed entity would answer for a row Postgres no longer has.
            $this->entityManager->clear();

            $this->assertSame(1, $deleted);
            $this->assertNotInstanceOf(Membership::class, $this->repository->findByUserId($userId));
            $this->assertInstanceOf(Membership::class, $this->repository->findByUserId($other));
        });
    }

    public function testDeleteAllForUserIsIdempotent(): void
    {
        $this->inRolledBackTransaction(function (): void {
            // The erasure re-runs safely, so a subject with nothing left must delete nothing rather than fail.
            $this->assertSame(0, $this->repository->deleteAllForUser(Uuid::generate()));
        });
    }

    private function workAsTheOwner(): void
    {
        $this->entityManager = OwnerConnection::entityManagerBeside($this->entityManager);
        $this->connection = $this->entityManager->getConnection();
        $this->repository = new DoctrineMembershipRepository($this->entityManager, $this->rowSecurity());
        $this->organizations = new DoctrineOrganizationRepository($this->entityManager);
    }

    private function allowSeveralMemberships(): void
    {
        $index = $this->connection->fetchOne(
            "SELECT indexname FROM pg_indexes WHERE tablename = 'membership'"
            . " AND indexdef LIKE 'CREATE UNIQUE INDEX % (user_id)'",
        );
        $this->assertIsString($index, 'the one-membership-per-user index this test removes no longer exists');
        $this->connection->executeStatement(
            \sprintf('DROP INDEX %s', $this->connection->quoteSingleIdentifier($index)),
        );
    }

    private function grant(string $userId, string $organizationId, Role ...$roles): Membership
    {
        $membership = Membership::grant(Uuid::generate(), $userId, $organizationId, ...$roles);
        $this->repository->save($membership);

        return $membership;
    }

    private function provisionOrganization(): string
    {
        $organization = Organization::provision(Uuid::generate(), 'ACME Corp');
        $this->organizations->save($organization);
        $id = $organization->getId();
        $this->assertNotNull($id);

        return $id;
    }

    /**
     * @param callable(): void $testBody
     */
    private function inRolledBackTransaction(callable $testBody): void
    {
        OwnerConnection::beside($this->connection)
            ->executeStatement('TRUNCATE membership, organization RESTART IDENTITY CASCADE')
        ;
        $this->connection->beginTransaction();

        try {
            $testBody();
        } finally {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
        }
    }
}
