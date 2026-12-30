<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Invitation;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Invitation\Domain\Entity\Invitation;
use Erpify\Iam\Invitation\Domain\Enum\InvitationStatus;
use Erpify\Iam\Invitation\Infrastructure\Persistence\Doctrine\DoctrineInvitationRepository;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Tenancy\Infrastructure\Dbal\EachOrganization;
use Erpify\Shared\Token\Domain\SingleUseToken;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Database\OwnerConnection;
use Erpify\Tests\Unit\Iam\Invitation\Domain\Entity\Mother\InvitationMother;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Proves the adapter against REAL Postgres, and in particular the erasure-facing bulk delete: the predicate
 * is `invited_user_id`, which is an indexed column and NOT the primary key, so it can match several rows and
 * must match only the subject's.
 *
 * Each test runs inside a transaction that truncates `iam_invitation` and always rolls back.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the adapter over the rows of two organizations
 * @SuppressWarnings("PHPMD.TooManyPublicMethods")
 * @SuppressWarnings("PHPMD.ExcessiveClassLength") the same
 */
#[CoversClass(DoctrineInvitationRepository::class)]
final class DoctrineInvitationRepositoryTest extends KernelTestCase
{
    use SeatsAnOrganization;

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private DoctrineInvitationRepository $repository;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->entityManager = $entityManager;
        $this->connection = $entityManager->getConnection();
        $this->enterOrganization();
        $this->seatOrganization(FixedTenantContext::OTHER_ORGANIZATION_ID);
        $this->repository = $this->repositoryOver($entityManager);
    }

    public function testDeleteAllForInvitedUserDropsEveryRowOfTheSubjectAndNobodyElses(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $userId = Uuid::generate();
            $other = Uuid::generate();
            $this->repository->save($this->acceptedBy($userId));
            $this->repository->save($this->acceptedBy($userId));
            $this->repository->save($this->acceptedBy($other));

            $deleted = $this->repository->deleteAllForInvitedUser($userId);

            // A directed bulk DELETE bypasses the identity map, so the assertions read a cleared manager.
            $this->entityManager->clear();

            $this->assertSame(2, $deleted);
            $this->assertSame(0, $this->countFor($userId));
            $this->assertSame(1, $this->countFor($other));
        });
    }

    /**
     * `find()` answers from the unit of work, so an entity this process manages keeps the digest it last wrote even
     * after another process replaced it. `findByIdFresh()` goes back to the table. The other process is a raw
     * `UPDATE`, which bypasses the identity map exactly as a concurrent writer does.
     */
    public function testFindByIdFreshSeesAWriteThatBypassedTheUnitOfWork(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $now = new DateTimeImmutable('2026-07-22T00:00:00+00:00');
            $first = SingleUseToken::mint(new DateTimeImmutable('2026-08-21T13:00:00+00:00'));
            $id = Uuid::generate();
            $invitation = Invitation::create(
                $id,
                FixedTenantContext::ORGANIZATION_ID,
                'invitee@erpify.test',
                $first->token,
            );
            $invitation->markSent();
            $invitation->pullDomainEvents();

            $this->repository->save($invitation);

            $replacement = SingleUseToken::mint(new DateTimeImmutable('2026-08-21T13:00:00+00:00'));
            $this->connection->executeStatement(
                'UPDATE iam_invitation SET token_hash = :hash WHERE id = :id',
                ['hash' => $replacement->token->toHash(), 'id' => $id],
            );

            $stale = $this->entityManager->find(Invitation::class, $id);
            $this->assertInstanceOf(Invitation::class, $stale);
            $this->assertTrue(
                $stale->verify($first->plaintext(), $now),
                'the premise: a plain read still holds the digest this process wrote',
            );

            $fresh = $this->repository->findByIdFresh($id);
            $this->assertInstanceOf(Invitation::class, $fresh);
            $this->assertFalse($fresh->verify($first->plaintext(), $now), 'the replaced link no longer verifies');
            $this->assertTrue($fresh->verify($replacement->plaintext(), $now), 'the live one does');
        });
    }

    public function testFindByIdFreshAnswersNullForAnUnknownIdAndForARowDeletedSinceItWasLoaded(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $this->assertNull($this->repository->findByIdFresh(Uuid::generate()), 'no such invitation');

            $invitation = $this->pending();
            $this->repository->save($invitation);
            $id = $invitation->getId() ?? $this->fail('A persisted invitation carries an id.');
            $this->assertInstanceOf(Invitation::class, $this->repository->findByIdFresh($id));

            $this->connection->executeStatement('DELETE FROM iam_invitation WHERE id = :id', ['id' => $id]);

            $this->assertNull($this->repository->findByIdFresh($id), 'a row another process deleted is absent');
        });
    }

    /**
     * As the owner, whom no policy holds: each read's own predicate is the subject, and under the application's role
     * the policy would answer for one that had been lost.
     */
    public function testAReadForAnOrganizationReachesNoOtherOnes(): void
    {
        $this->entityManager = OwnerConnection::entityManagerBeside($this->entityManager);
        $this->connection = $this->entityManager->getConnection();
        $this->repository = $this->repositoryOver($this->entityManager);

        $this->connection->beginTransaction();

        try {
            $theirs = $this->pending(organizationId: FixedTenantContext::OTHER_ORGANIZATION_ID);
            $userId = $theirs->invitedUserId();
            $address = $theirs->address();
            $this->repository->save($theirs);
            $id = (string) $theirs->getId();
            [$ours, $other] = [FixedTenantContext::ORGANIZATION_ID, FixedTenantContext::OTHER_ORGANIZATION_ID];

            $this->assertNotInstanceOf(Invitation::class, $this->repository->findByIdForUpdate($ours, $id));
            $this->assertNotInstanceOf(
                Invitation::class,
                $this->repository->findSentByInvitedUserForUpdate($ours, $userId),
            );
            $this->assertSame(0, $this->repository->deletePendingTo($ours, $address));

            $this->assertSame($theirs, $this->repository->findByIdForUpdate($other, $id));
            $this->assertSame($theirs, $this->repository->findSentByInvitedUserForUpdate($other, $userId));
            $this->assertSame(1, $this->repository->deletePendingTo($other, $address));
        } finally {
            $this->connection->rollBack();
        }
    }

    /**
     * An erasure is about the person, and it deletes what every organization that invited them holds.
     */
    public function testDeleteAllForInvitedUserReachesTheInvitationsOfEveryOrganization(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $userId = Uuid::generate();
            $this->repository->save($this->acceptedBy($userId));
            $this->enterOrganization(FixedTenantContext::OTHER_ORGANIZATION_ID);
            $this->repository->save($this->acceptedBy($userId, FixedTenantContext::OTHER_ORGANIZATION_ID));

            $this->assertSame(2, $this->countFor($userId));
            $this->assertSame(2, $this->repository->deleteAllForInvitedUser($userId));
            $this->assertSame(0, $this->countFor($userId));
        });
    }

    public function testAnErasureOfOneOrganizationLeavesTheInvitationOfTheOther(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $userId = Uuid::generate();
            $this->repository->save($this->acceptedBy($userId));
            $this->enterOrganization(FixedTenantContext::OTHER_ORGANIZATION_ID);
            $this->repository->save(
                $this->acceptedBy($userId, FixedTenantContext::OTHER_ORGANIZATION_ID),
            );

            $this->assertSame(
                1,
                $this->repository->deleteAllForInvitedUser($userId, FixedTenantContext::ORGANIZATION_ID),
            );
            $this->assertSame(1, $this->countFor($userId));
            $this->assertSame(
                1,
                $this->repository->deleteAllForInvitedUser($userId, FixedTenantContext::OTHER_ORGANIZATION_ID),
            );
        });
    }

    public function testDeleteAllForInvitedUserIsIdempotent(): void
    {
        $this->inRolledBackTransaction(function (): void {
            // The erasure re-runs safely, so a subject with nothing left must delete nothing rather than fail.
            $this->assertSame(0, $this->repository->deleteAllForInvitedUser(Uuid::generate()));
        });
    }

    public function testSaveThenFindByIdFreshRoundTripsAndTheLockingReadResolvesTheSameRow(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $invitation = $this->pending();
            $this->repository->save($invitation);
            $id = $invitation->getId();
            $this->assertNotNull($id);

            $this->entityManager->clear();

            $found = $this->repository->findByIdFresh($id);
            $this->assertInstanceOf(Invitation::class, $found);
            $this->assertSame(InvitationStatus::SENT, $found->status());
            $this->assertSame($invitation->address(), $found->address());
            $this->assertSame([Role::VIEWER], $found->roles());
            // Must run inside a transaction — this one does — because the lock has to be held until commit.
            $locked = $this->repository->findByIdForUpdate(FixedTenantContext::ORGANIZATION_ID, $id);
            $this->assertInstanceOf(Invitation::class, $locked);
            $this->assertNotInstanceOf(Invitation::class, $this->repository->findByIdFresh(Uuid::generate()));
        });
    }

    public function testTheLockingReadReturnsThePendingInvitationTheIdIsOfAndNoEndedOne(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $pending = $this->pending();
            $ended = $this->acceptedBy(Uuid::generate());

            foreach ([$this->pending('another@erpify.test'), $ended, $pending] as $invitation) {
                $this->repository->save($invitation);
            }

            $this->entityManager->clear();
            $find = fn (string $userId): ?Invitation => $this->repository->findSentByInvitedUserForUpdate(
                FixedTenantContext::ORGANIZATION_ID,
                $userId,
            );

            $this->assertSame($pending->getId(), $find($pending->invitedUserId())?->getId());
            $this->assertNotInstanceOf(Invitation::class, $find($ended->invitedUserId()));
            $this->assertNotInstanceOf(Invitation::class, $find(Uuid::generate()));
        });
    }

    /** What the use case answers under the address lock, the index answers without it. */
    public function testAnOrganizationHasOnePendingInvitationToAnAddress(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $ended = $this->pending();
            $this->repository->save($ended);
            $ended->revoke();
            $this->repository->save($ended);
            $this->repository->save($this->pending());

            $this->expectException(UniqueConstraintViolationException::class);
            $this->repository->save($this->pending());
        });
    }

    public function testThePendingOnesToAnAddressAreDeletedInOneOrganizationOrInAll(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $ours = $this->pending();
            $accepted = $this->acceptedBy(Uuid::generate());

            foreach ([$ours, $accepted, $this->pending('another@erpify.test')] as $invitation) {
                $this->repository->save($invitation);
            }

            $this->enterOrganization(FixedTenantContext::OTHER_ORGANIZATION_ID);
            $theirs = $this->pending(organizationId: FixedTenantContext::OTHER_ORGANIZATION_ID);
            $this->repository->save($theirs);
            $address = $ours->address();

            $this->assertSame(
                1,
                $this->repository->deletePendingTo(FixedTenantContext::OTHER_ORGANIZATION_ID, $address),
            );
            $this->enterOrganization();
            $this->assertSame(1, $this->repository->deleteEveryPendingTo($address));
            $this->assertSame(0, $this->repository->deleteEveryPendingTo($address));

            $this->entityManager->clear();
            $this->assertInstanceOf(
                Invitation::class,
                $this->repository->findByIdFresh((string) $accepted->getId()),
            );
        });
    }

    public function testThePurgeTakesAnOrderedRowLockBeforeItsBulkDelete(): void
    {
        // The bulk `DELETE` admits no `ORDER BY`, so on its own it locks the subject's rows in whatever direction
        // the plan walks them, and two erasures of one person could each hold a row the other waits for.
        //
        // Observed through `pg_locks` on this backend: the ordered `SELECT … FOR UPDATE` takes RowShareLock on
        // the relation, which a `DELETE` alone never does — it takes RowExclusiveLock. Deleting the locking
        // read leaves the delete working, the counts identical and every other assertion green, so this mode
        // is the only thing in the suite that goes red on it.
        $this->inRolledBackTransaction(function (): void {
            $userId = Uuid::generate();
            $this->repository->save($this->acceptedBy($userId));
            $this->repository->save($this->acceptedBy($userId));

            $this->entityManager->clear();

            $this->assertSame(2, $this->repository->deleteAllForInvitedUser($userId), 'the seed deleted nothing');

            $modes = $this->lockModesHeldOnInvitations();
            $this->assertContains('RowExclusiveLock', $modes, 'the bulk delete did not run');
            $this->assertContains(
                'RowShareLock',
                $modes,
                'deleteAllForInvitedUser must lock its rows in id order before deleting them — a bulk DELETE '
                . 'cannot carry ORDER BY, so without that read it walks the set in plan order.',
            );
        });
    }

    public function testTheRevocableReadActuallyTakesTheRowLockItPromises(): void
    {
        // The lock is the load-bearing claim of this port: it is what makes a concurrent accept drop out of the
        // set instead of leaving the revocation to abort on it. Nothing else in the suite can see it — the
        // in-memory double cannot, and the Behat budget counts queries, not lock modes — so deleting
        // `setLockMode(...)` would leave every other assertion green.
        //
        // Observed through `pg_locks` on this backend rather than from a second connection: the fixture row is
        // written inside the transaction this class always rolls back, so no other session can see it to
        // contend for. `SELECT … FOR UPDATE` takes RowShareLock on the relation where a plain SELECT takes only
        // AccessShareLock, and the difference is visible while the transaction is still open.
        $this->inRolledBackTransaction(function (): void {
            $live = $this->pending();
            $this->repository->save($live);
            $this->entityManager->clear();

            $this->repository->findSentByInvitedUserForUpdate(
                FixedTenantContext::ORGANIZATION_ID,
                $live->invitedUserId(),
            );

            $this->assertContains(
                'RowShareLock',
                $this->lockModesHeldOnInvitations(),
                'findSentByInvitedUserForUpdate must read FOR UPDATE — a plain read takes AccessShareLock only',
            );
        });
    }

    /**
     * @return list<string>
     */
    private function lockModesHeldOnInvitations(): array
    {
        /** @phpstan-var list<string> */
        return $this->connection->fetchFirstColumn(
            'SELECT l.mode FROM pg_locks l JOIN pg_class c ON c.oid = l.relation '
            . 'WHERE c.relname = :table AND l.pid = pg_backend_pid()',
            ['table' => 'iam_invitation'],
        );
    }

    private function countFor(string $userId): int
    {
        // count(*) surfaces as an int or a numeric string depending on the driver.
        $count = $this->rowSecurity()->provenBy($userId, fn (): mixed => $this->connection->fetchOne(
            'SELECT count(*) FROM iam_invitation WHERE invited_user_id = :userId',
            ['userId' => $userId],
        ));

        return \is_numeric($count) ? (int) $count : -1;
    }

    private function pending(
        string $address = InvitationMother::DEFAULT_ADDRESS,
        string $organizationId = FixedTenantContext::ORGANIZATION_ID,
    ): Invitation {
        return InvitationMother::pending(Uuid::generate(), $address, $organizationId, Role::VIEWER);
    }

    private function acceptedBy(
        string $personId,
        string $organizationId = FixedTenantContext::ORGANIZATION_ID,
    ): Invitation {
        $invitation = $this->pending(organizationId: $organizationId);
        $invitation->accept($personId);
        $invitation->pullDomainEvents();

        return $invitation;
    }

    private function repositoryOver(EntityManagerInterface $entityManager): DoctrineInvitationRepository
    {
        return new DoctrineInvitationRepository(
            $entityManager,
            $this->rowSecurity(),
            new EachOrganization($entityManager->getConnection(), $this->rowSecurity()),
        );
    }

    /**
     * @param callable(): void $testBody
     */
    private function inRolledBackTransaction(callable $testBody): void
    {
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
