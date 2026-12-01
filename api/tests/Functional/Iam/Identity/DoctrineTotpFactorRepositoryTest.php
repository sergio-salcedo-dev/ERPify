<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Domain\Entity\TotpFactor;
use Erpify\Iam\Identity\Domain\Enum\SecondFactorState;
use Erpify\Iam\Identity\Domain\Repository\TotpFactorRepository;
use Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine\DoctrineTotpFactorRepository;
use Erpify\Shared\Uuid\Domain\Uuid;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The unlocked read the minting re-check leans on: an identity holds an enabled factor only when its row carries an
 * enablement instant. A pending enrolment is not one, and neither is an identity with no row — the two states in
 * which a login was rightly told "not required".
 *
 * Each test runs inside a rolled-back transaction and leaves nothing behind.
 *
 * @internal
 */
#[CoversClass(DoctrineTotpFactorRepository::class)]
final class DoctrineTotpFactorRepositoryTest extends KernelTestCase
{
    private const string AT = '2041-03-07T10:15:20+00:00';

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private TotpFactorRepository $factors;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->entityManager = $entityManager;
        $this->connection = $entityManager->getConnection();

        $factors = self::getContainer()->get(TotpFactorRepository::class);
        $this->assertInstanceOf(DoctrineTotpFactorRepository::class, $factors);
        $this->factors = $factors;
    }

    public function testOnlyAnEnabledFactorCounts(): void
    {
        $this->connection->beginTransaction();

        try {
            $enabled = $this->seed(true);
            $pending = $this->seed(false);

            $this->assertTrue($this->factors->hasEnabledFactor($enabled));
            $this->assertFalse($this->factors->hasEnabledFactor($pending), 'a pending enrolment gates nothing');
            $this->assertFalse($this->factors->hasEnabledFactor(Uuid::generate()), 'no row is no factor');
        } finally {
            $this->connection->rollBack();
            $this->entityManager->clear();
        }
    }

    /**
     * The back-office detail reads both bits in one statement: a pending enrolment and no row are both "not enabled",
     * and a hard-locked enabled factor is told apart from an unlocked one.
     */
    public function testTheStateTellsAPendingAnEnabledAndALockedFactorApart(): void
    {
        $this->connection->beginTransaction();

        try {
            $enabled = $this->seed(true);
            $pending = $this->seed(false);
            $locked = $this->seedLocked();

            $this->assertSame(SecondFactorState::Enabled, $this->factors->stateOf($enabled));
            $this->assertSame(SecondFactorState::NotEnabled, $this->factors->stateOf($pending));
            $this->assertSame(SecondFactorState::NotEnabled, $this->factors->stateOf(Uuid::generate()));
            $this->assertSame(SecondFactorState::Locked, $this->factors->stateOf($locked));
        } finally {
            $this->connection->rollBack();
            $this->entityManager->clear();
        }
    }

    private function seedLocked(): string
    {
        $userId = Uuid::generate();
        $at = new DateTimeImmutable(self::AT);
        $factor = TotpFactor::enrol(Uuid::generate(), $userId, Uuid::generate(), 'not-a-real-ciphertext', $at);
        $factor->enable(59_000_000, $at);

        for ($refusal = 0; $refusal < TotpFactor::MAX_FAILED_CODES; ++$refusal) {
            $factor->recordRefusedCode($at);
        }

        $this->factors->save($factor);
        $this->entityManager->flush();

        return $userId;
    }

    private function seed(bool $enabled): string
    {
        $userId = Uuid::generate();
        $at = new DateTimeImmutable(self::AT);
        $factor = TotpFactor::enrol(Uuid::generate(), $userId, Uuid::generate(), 'not-a-real-ciphertext', $at);

        if ($enabled) {
            $factor->enable(59_000_000, $at);
        }

        $this->factors->save($factor);
        $this->entityManager->flush();

        return $userId;
    }
}
