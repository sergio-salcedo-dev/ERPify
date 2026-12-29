<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Session;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Session\Domain\Entity\Session;
use Erpify\Iam\Session\Infrastructure\Persistence\Doctrine\DbalRetiredSessions;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The retention sweep against REAL Postgres, apart from the rest of the adapter because it is the one
 * statement that DELETES: the reads and the revocations can be wrong and leave the table intact, while an
 * over-wide window here destroys rows nothing can bring back.
 *
 * What the unit cases over the double cannot say is exactly what these say: that the two branches are
 * disjoint in SQL and that `NULL`/comparison semantics behave as the windows assume. Each test runs inside a
 * transaction that truncates `iam_session` and always rolls back.
 *
 * @internal
 */
#[CoversClass(DbalRetiredSessions::class)]
final class DoctrineSessionRetentionTest extends KernelTestCase
{
    use SeatsAnOrganization;

    private const string NOW = '2026-07-10T12:00:00+00:00';

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private DbalRetiredSessions $retired;

    private bool $ofAnother = false;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $entityManager);
        // The sweep's own session would not see the rows of this one's open transaction, so both run as the owner,
        // which no policy holds either.
        $this->entityManager = OwnerConnection::entityManagerBeside($entityManager);
        $this->connection = $this->entityManager->getConnection();
        $this->seatOrganization();
        $this->seatOrganization(FixedTenantContext::OTHER_ORGANIZATION_ID);
        $clock = FixedClock::at(self::NOW);
        SystemClock::set($clock);
        $this->retired = new DbalRetiredSessions($this->connection);
    }

    public function testDropsBothKindsOfDeadRowAndLeavesTheRestAlone(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $now = new DateTimeImmutable(self::NOW);
            $userId = Uuid::generate();

            $this->saveRevokedSession($userId, '-31 days');   // past the revocation window
            $this->saveRevokedSession($userId, '-30 days');   // exactly on it — the window is strict
            $this->saveActiveSession($userId, '-91 days');
            $this->saveActiveSession($userId, '-90 days');
            $this->saveActiveSession($userId, '+1 hour');

            $this->entityManager->clear();

            $deleted = $this->retired->deleteRetired($now->modify('-30 days'), $now->modify('-90 days'));

            // Two of five, with the survivors counted rather than inferred: an off-by-one on either window
            // moves this to 3, while a statement matching everything moves it to 5.
            $this->assertSame(2, $deleted);
            $this->assertSame(3, $this->rowCountForUser($userId));
        });
    }

    public function testARevocationCannotExtendTheLifeOfAnAlreadyLapsedSession(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $now = new DateTimeImmutable(self::NOW);
            $userId = Uuid::generate();

            // Revoked yesterday, lapsed two hundred days before that. The expiry branch names no status
            // precisely so this row goes: a bulk revocation stamps `revoked_at = now` on every ACTIVE row of a
            // user including long-expired ones, so restricting that branch to ACTIVE would let an ordinary
            // password change buy a months-dead row another thirty days of holding ip/device.
            $this->saveRevokedSession($userId, '-1 day', expiryOffset: '-200 days');
            $this->entityManager->clear();

            $deleted = $this->retired->deleteRetired($now->modify('-30 days'), $now->modify('-90 days'));

            $this->assertSame(1, $deleted);
            $this->assertSame(0, $this->rowCountForUser($userId));
        });
    }

    public function testKeepsARevokedSessionStillInsideBothWindows(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $now = new DateTimeImmutable(self::NOW);
            $userId = Uuid::generate();
            $this->saveRevokedSession($userId, '-1 day');
            $this->entityManager->clear();

            $deleted = $this->retired->deleteRetired($now->modify('-30 days'), $now->modify('-90 days'));

            $this->assertSame(0, $deleted);
            $this->assertSame(1, $this->rowCountForUser($userId));
        });
    }

    public function testASecondSweepAtTheSameInstantRemovesNothing(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $now = new DateTimeImmutable(self::NOW);
            $userId = Uuid::generate();
            $this->saveRevokedSession($userId, '-31 days');
            $this->entityManager->clear();

            $revokedBefore = $now->modify('-30 days');
            $expiredBefore = $now->modify('-90 days');

            $this->assertSame(1, $this->retired->deleteRetired($revokedBefore, $expiredBefore));
            $this->assertSame(0, $this->retired->deleteRetired($revokedBefore, $expiredBefore));
        });
    }

    private function saveRevokedSession(string $userId, string $revokedOffset, string $expiryOffset = '+1 hour'): void
    {
        $now = new DateTimeImmutable(self::NOW);
        $session = $this->newSession($userId, $expiryOffset);

        // The aggregate stamps `revokedAt` from the ambient clock, so it is moved to the revocation instant
        // for the revocation alone and handed back to `NOW`, the instant the repository was given.
        SystemClock::set(new FixedClock($now->modify($revokedOffset)));

        try {
            $session->revoke();
        } finally {
            SystemClock::set(FixedClock::at(self::NOW));
        }

        $session->pullDomainEvents();
        $this->entityManager->persist($session);
        $this->entityManager->flush();
    }

    private function saveActiveSession(string $userId, string $expiryOffset): void
    {
        $this->entityManager->persist($this->newSession($userId, $expiryOffset));
        $this->entityManager->flush();
    }

    /** Each is of the other organization than the one before, so a sweep held to one of them deletes too few. */
    private function newSession(string $userId, string $expiryOffset): Session
    {
        $this->ofAnother = !$this->ofAnother;
        $now = new DateTimeImmutable(self::NOW);
        $session = Session::start(
            Uuid::generate(),
            $userId,
            $this->ofAnother ? FixedTenantContext::OTHER_ORGANIZATION_ID : FixedTenantContext::ORGANIZATION_ID,
            'Chrome on macOS',
            '203.0.113.7',
            $now->modify($expiryOffset),
        );
        $session->pullDomainEvents();

        return $session;
    }

    private function rowCountForUser(string $userId): int
    {
        $count = $this->connection->fetchOne(
            'SELECT COUNT(*) FROM iam_session WHERE user_id = CAST(:id AS uuid)',
            ['id' => $userId],
        );

        return \is_numeric($count) ? (int) $count : 0;
    }

    /**
     * @param callable(): void $testBody
     */
    private function inRolledBackTransaction(callable $testBody): void
    {
        $this->connection->beginTransaction();

        try {
            $this->connection
                ->executeStatement('TRUNCATE iam_session RESTART IDENTITY CASCADE')
            ;
            $testBody();
        } finally {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
        }
    }
}
