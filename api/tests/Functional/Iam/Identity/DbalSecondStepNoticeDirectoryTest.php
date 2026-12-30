<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Application\CorruptIdentityRow;
use Erpify\Iam\Identity\Domain\Entity\TotpFactor;
use Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine\DbalSecondStepNoticeDirectory;
use Erpify\Shared\Uuid\Domain\Uuid;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Drives the notice sweep's candidate query against real Postgres: a factor is a candidate while its lock is untold
 * or it holds cleared refusals not yet told, and in no other state; and the candidates come back in id order, which
 * is what keeps the sweep deterministic from one tick to the next.
 *
 * Ids are generated per run and asserted by containment, so other rows in the database can neither make this pass
 * nor fail it. Each test runs inside a rolled-back transaction and leaves nothing behind.
 *
 * @internal
 */
#[CoversClass(DbalSecondStepNoticeDirectory::class)]
final class DbalSecondStepNoticeDirectoryTest extends KernelTestCase
{
    private const string AT = '2041-03-07T10:15:20+00:00';

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->entityManager = $entityManager;
        $this->connection = $entityManager->getConnection();
    }

    public function testOnlyAnUntoldLockOrUntoldClearedRefusalsAreCandidates(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $untoldLock = $this->seed(function (TotpFactor $factor): void {
                $this->lock($factor);
            });
            $toldLock = $this->seed(function (TotpFactor $factor): void {
                $this->lock($factor);
                $factor->markLockNoticeSent(1, $this->at());
            });
            $untoldClearing = $this->seed(function (TotpFactor $factor): void {
                $this->clearRefusals($factor);
            });
            $toldClearing = $this->seed(function (TotpFactor $factor): void {
                $this->clearRefusals($factor);
                $factor->markClearedFailuresNoticeSent($factor->clearedFailuresPendingNotice(), $this->at());
            });
            $quiet = $this->seed(static function (TotpFactor $factor): void {
                $factor->recordRefusedCode(new DateTimeImmutable(self::AT));
            });

            $owed = (new DbalSecondStepNoticeDirectory($this->connection))->owedNotices();

            $this->assertContains($untoldLock, $owed);
            $this->assertContains($untoldClearing, $owed);
            $this->assertNotContains($toldLock, $owed, 'a lock already told is told once');
            $this->assertNotContains($toldClearing, $owed, 'cleared refusals already told are not owed again');
            $this->assertNotContains($quiet, $owed, 'a refusal under the thresholds owes nothing');
        });
    }

    /**
     * The columns hold whole seconds, so two locks tripped inside one are told apart by nothing but their ordinal.
     */
    public function testALockTrippedInTheStoredSecondOfTheOneToldIsStillOwed(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $userId = $this->seed(function (TotpFactor $factor): void {
                $factor->replaceRecoveryCodes(['digest-a'], $this->at());
                $this->lock($factor);
                $factor->acceptRecoveryCode('digest-a', $this->at());
                $this->lock($factor);
            });
            $this->entityManager->clear();
            $factor = $this->entityManager->getRepository(TotpFactor::class)->findOneBy(['userId' => $userId]);
            $this->assertInstanceOf(TotpFactor::class, $factor);

            $factor->markLockNoticeSent(1, $this->at());
            $factor->markClearedFailuresNoticeSent($factor->clearedFailuresPendingNotice(), $this->at());
            $factor->markRecoveryCodeNoticeSent(1, $this->at());
            $this->entityManager->flush();

            $this->assertSame(2, $factor->untoldLock());
            $this->assertContains($userId, (new DbalSecondStepNoticeDirectory($this->connection))->owedNotices());
        });
    }

    /**
     * Seeded in descending id order: ids minted in sequence are already ascending, so only rows inserted backwards
     * make physical order and id order disagree, and the clause the only thing that can produce the assertion.
     */
    public function testTheCandidatesComeBackInIdOrder(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $ids = [Uuid::generate(), Uuid::generate(), Uuid::generate()];
            \rsort($ids, SORT_STRING);

            foreach ($ids as $id) {
                $this->seed(function (TotpFactor $factor): void {
                    $this->lock($factor);
                }, $id);
            }

            $mine = \array_values(\array_filter(
                (new DbalSecondStepNoticeDirectory($this->connection))->owedNotices(),
                static fn (string $id): bool => \in_array($id, $ids, true),
            ));

            $ascending = $ids;
            \sort($ascending, SORT_STRING);
            $this->assertSame($ascending, $mine);
        });
    }

    public function testACorruptRowStopsTheSweepRatherThanShrinkingIt(): void
    {
        $connection = $this->createStub(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn([42]);

        $this->expectException(CorruptIdentityRow::class);

        (new DbalSecondStepNoticeDirectory($connection))->owedNotices();
    }

    /**
     * An enabled factor of a fresh identity, shaped by `$shape` and written through the ORM mapping; the schema holds
     * no foreign key into `identity_user`, so no identity row is needed behind it.
     *
     * @param callable(TotpFactor): void $shape
     */
    private function seed(callable $shape, ?string $userId = null): string
    {
        $userId ??= Uuid::generate();
        $factor = TotpFactor::enrol(Uuid::generate(), $userId, Uuid::generate(), 'not-a-real-ciphertext', $this->at());
        $factor->enable(59_000_000, $this->at());
        $shape($factor);

        $this->entityManager->persist($factor);
        $this->entityManager->flush();

        return $userId;
    }

    private function lock(TotpFactor $factor): void
    {
        for ($refusal = 0; $refusal < TotpFactor::MAX_FAILED_CODES; ++$refusal) {
            $factor->recordRefusedCode($this->at());
        }

        $this->assertTrue($factor->isSecondStepLocked());
    }

    private function clearRefusals(TotpFactor $factor): void
    {
        for ($refusal = 0; $refusal < TotpFactor::CLEARED_FAILURES_NOTICE_THRESHOLD; ++$refusal) {
            $factor->recordRefusedCode($this->at());
        }

        $factor->acceptCode(59_000_010, $this->at());
        $this->assertSame(TotpFactor::CLEARED_FAILURES_NOTICE_THRESHOLD, $factor->clearedFailuresPendingNotice());
    }

    private function at(): DateTimeImmutable
    {
        return new DateTimeImmutable(self::AT);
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

            $this->entityManager->clear();
        }
    }
}
