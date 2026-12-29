<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Invitation;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Invitation\Domain\Entity\Invitation;
use Erpify\Iam\Invitation\Domain\Enum\InvitationStatus;
use Erpify\Iam\Invitation\Infrastructure\Persistence\Doctrine\DoctrineInvitationRepository;
use Erpify\Shared\Token\Domain\SingleUseToken;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Database\OwnerConnection;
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
        $this->repository = new DoctrineInvitationRepository($entityManager, $this->rowSecurity());
    }

    public function testDeleteAllForInvitedUserDropsEveryRowOfTheSubjectWhateverItsState(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $userId = Uuid::generate();
            $other = Uuid::generate();
            $this->repository->save($this->invitationFor($userId));
            // A retired invitation still carries the invited person's id, so the erasure has to reach it too.
            $accepted = $this->invitationFor($userId);
            $accepted->markSent();
            $accepted->accept();

            $this->repository->save($accepted);
            $this->repository->save($this->invitationFor($other));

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
            $invitation = Invitation::create($id, FixedTenantContext::ORGANIZATION_ID, Uuid::generate(), $first->token);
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

            $invitation = $this->invitationFor(Uuid::generate());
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
        $this->repository = new DoctrineInvitationRepository($this->entityManager, $this->rowSecurity());

        $this->connection->beginTransaction();

        try {
            $userId = Uuid::generate();
            $theirs = $this->invitationFor($userId, organizationId: FixedTenantContext::OTHER_ORGANIZATION_ID);
            $theirs->markSent();
            $theirs->pullDomainEvents();

            $this->repository->save($theirs);
            $id = (string) $theirs->getId();
            [$ours, $other] = [FixedTenantContext::ORGANIZATION_ID, FixedTenantContext::OTHER_ORGANIZATION_ID];

            $this->assertNotInstanceOf(Invitation::class, $this->repository->findByIdForUpdate($ours, $id));
            $this->assertSame([], $this->repository->findSentByInvitedUserForUpdate($ours, $userId));
            $this->assertFalse($this->repository->hasInvited($ours, $userId));

            $this->assertSame($theirs, $this->repository->findByIdForUpdate($other, $id));
            $this->assertSame([$theirs], $this->repository->findSentByInvitedUserForUpdate($other, $userId));
            $this->assertTrue($this->repository->hasInvited($other, $userId));
            $this->assertSame($other, $this->repository->organizationOf($id));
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
            $this->repository->save($this->invitationFor($userId));
            $this->enterOrganization(FixedTenantContext::OTHER_ORGANIZATION_ID);
            $this->repository->save(
                $this->invitationFor($userId, organizationId: FixedTenantContext::OTHER_ORGANIZATION_ID),
            );

            $this->assertSame(2, $this->countFor($userId));
            $this->assertSame(2, $this->repository->deleteAllForInvitedUser($userId));
            $this->assertSame(0, $this->countFor($userId));
        });
    }

    public function testAnErasureOfOneOrganizationLeavesTheInvitationOfTheOther(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $userId = Uuid::generate();
            $this->repository->save($this->invitationFor($userId));
            $this->enterOrganization(FixedTenantContext::OTHER_ORGANIZATION_ID);
            $this->repository->save(
                $this->invitationFor($userId, organizationId: FixedTenantContext::OTHER_ORGANIZATION_ID),
            );

            $this->assertSame(
                1,
                $this->repository->deleteAllForInvitedUser($userId, FixedTenantContext::ORGANIZATION_ID),
            );
            $this->assertSame(1, $this->countFor($userId));
            $this->assertTrue($this->repository->hasInvited(FixedTenantContext::OTHER_ORGANIZATION_ID, $userId));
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
            $invitation = $this->invitationFor(Uuid::generate());
            $this->repository->save($invitation);
            $id = $invitation->getId();
            $this->assertNotNull($id);

            $this->entityManager->clear();

            $found = $this->repository->findByIdFresh($id);
            $this->assertInstanceOf(Invitation::class, $found);
            $this->assertSame(InvitationStatus::CREATED, $found->status());
            // Must run inside a transaction — this one does — because the lock has to be held until commit.
            $locked = $this->repository->findByIdForUpdate(FixedTenantContext::ORGANIZATION_ID, $id);
            $this->assertInstanceOf(Invitation::class, $locked);
            $this->assertNotInstanceOf(Invitation::class, $this->repository->findByIdFresh(Uuid::generate()));
        });
    }

    public function testTheLockingReadReturnsOnlyTheSubjectsStillRevocableInvitations(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $userId = Uuid::generate();

            $live = $this->invitationFor($userId);
            $live->markSent();

            $secondLive = $this->invitationFor($userId);
            $secondLive->markSent();
            // Not revocable: never delivered, already consumed, and somebody else's.
            $undelivered = $this->invitationFor($userId);
            $spent = $this->invitationFor($userId);
            $spent->markSent();
            $spent->accept();

            $foreign = $this->invitationFor(Uuid::generate());
            $foreign->markSent();

            foreach ([$live, $secondLive, $undelivered, $spent, $foreign] as $invitation) {
                $this->repository->save($invitation);
            }

            $this->entityManager->clear();

            // Runs inside a transaction — this one does — because `FOR UPDATE` needs the lock held to commit.
            $revocable = $this->repository->findSentByInvitedUserForUpdate(
                FixedTenantContext::ORGANIZATION_ID,
                $userId,
            );

            // Sorted on both sides: membership of the set is this test's whole claim, and comparing it
            // order-free keeps it from going red for the reason the sibling below owns.
            $foundIds = \array_map(static fn (Invitation $found): ?string => $found->getId(), $revocable);
            \sort($foundIds);
            $expectedIds = [$live->getId(), $secondLive->getId()];
            \sort($expectedIds);

            $this->assertCount(2, $revocable);
            $this->assertSame($expectedIds, $foundIds);
            $this->assertSame(
                [],
                $this->repository->findSentByInvitedUserForUpdate(
                    FixedTenantContext::ORGANIZATION_ID,
                    Uuid::generate(),
                ),
            );
        });
    }

    public function testTheRevocableSetComesBackAscendingByIdWhateverOrderItWasWrittenIn(): void
    {
        // One of the two statements here that lock a SET rather than a row, and Postgres guarantees no scan
        // order across plans — so two concurrent revocations of the same invitee can walk the same rows in
        // opposite directions and deadlock on each other. The ordering clause is what forbids that, and
        // nothing else in the suite goes red if it is deleted: the membership assertion above sorts both
        // sides, both `pg_locks` siblings see their modes either way, and no caller reads the order.
        //
        // The rows are written in DESCENDING id order on purpose. Unsorted, the scan returns them the way it
        // finds them — insertion order on a freshly truncated table — so the expectation and the accident
        // point in opposite directions and the assertion can only pass because of the clause.
        $this->inRolledBackTransaction(function (): void {
            $userId = Uuid::generate();
            $ascendingIds = [Uuid::generate(), Uuid::generate(), Uuid::generate()];
            \sort($ascendingIds);

            foreach (\array_reverse($ascendingIds) as $invitationId) {
                $invitation = $this->invitationFor($userId, $invitationId);
                $invitation->markSent();
                $this->repository->save($invitation);
            }

            $this->entityManager->clear();

            $revocable = $this->repository->findSentByInvitedUserForUpdate(
                FixedTenantContext::ORGANIZATION_ID,
                $userId,
            );

            $this->assertCount(3, $revocable, 'the seed inserted nothing, so the order below proves nothing');
            $this->assertSame(
                $ascendingIds,
                \array_map(static fn (Invitation $found): ?string => $found->getId(), $revocable),
                'findSentByInvitedUserForUpdate must lock the set in a fixed direction — without ORDER BY, two '
                . 'concurrent revocations of one invitee can acquire the same rows in opposite orders.',
            );
        });
    }

    public function testThePurgeTakesAnOrderedRowLockBeforeItsBulkDelete(): void
    {
        // The bulk `DELETE` is the erasure chain's first acquisition on this table, and it admits no
        // `ORDER BY` — so on its own it locks the subject's rows in whatever direction the plan walks them,
        // while its sibling read above locks an overlapping set ascending by id. Two directions over shared
        // rows is an ABBA within one table, reachable by a revocation racing an erasure of one invitee.
        //
        // Observed through `pg_locks` on this backend: the ordered `SELECT … FOR UPDATE` takes RowShareLock on
        // the relation, which a `DELETE` alone never does — it takes RowExclusiveLock. Deleting the locking
        // read leaves the delete working, the counts identical and every other assertion green, so this mode
        // is the only thing in the suite that goes red on it.
        $this->inRolledBackTransaction(function (): void {
            $userId = Uuid::generate();
            $this->repository->save($this->invitationFor($userId));
            $this->repository->save($this->invitationFor($userId));

            $this->entityManager->clear();

            $this->assertSame(2, $this->repository->deleteAllForInvitedUser($userId), 'the seed deleted nothing');

            $modes = $this->lockModesHeldOnInvitations();
            $this->assertContains('RowExclusiveLock', $modes, 'the bulk delete did not run');
            $this->assertContains(
                'RowShareLock',
                $modes,
                'deleteAllForInvitedUser must lock its rows in id order before deleting them — a bulk DELETE '
                . 'cannot carry ORDER BY, so without that read it walks the set in plan order while '
                . 'findSentByInvitedUserForUpdate walks it ascending.',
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
            $userId = Uuid::generate();
            $live = $this->invitationFor($userId);
            $live->markSent();

            $this->repository->save($live);
            $this->entityManager->clear();

            $this->repository->findSentByInvitedUserForUpdate(
                FixedTenantContext::ORGANIZATION_ID,
                $userId,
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

    private function invitationFor(
        string $userId,
        ?string $invitationId = null,
        string $organizationId = FixedTenantContext::ORGANIZATION_ID,
    ): Invitation {
        $generated = SingleUseToken::mint(new DateTimeImmutable('2026-07-21T13:00:00+00:00'));
        $invitation = Invitation::create(
            $invitationId ?? Uuid::generate(),
            $organizationId,
            $userId,
            $generated->token,
        );
        $invitation->pullDomainEvents();

        return $invitation;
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
