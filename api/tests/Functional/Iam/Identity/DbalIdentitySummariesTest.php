<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Application\Directory\IdentitySummaries;
use Erpify\Iam\Identity\Application\Directory\IdentitySummary;
use Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine\DbalIdentitySummaries;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\DataFixtures\UserFixtureFactory;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The published batch read of identity display data, against real Postgres. Each test runs inside a
 * rolled-back transaction and leaves nothing behind.
 *
 * @internal
 */
#[CoversClass(DbalIdentitySummaries::class)]
#[CoversClass(IdentitySummary::class)]
final class DbalIdentitySummariesTest extends KernelTestCase
{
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
        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }
        $this->entityManager->clear();
        parent::tearDown();
    }

    public function testItIsThePortTheContainerPublishes(): void
    {
        $this->assertInstanceOf(DbalIdentitySummaries::class, self::getContainer()->get(IdentitySummaries::class));
    }

    /**
     * The summary states the register's own tokens, whatever state the identity is in, and nothing else:
     * the exact property set is asserted, so a credential column joining the select would fail here.
     */
    public function testItSummarisesEachIdentityAskedForWhateverItsStatus(): void
    {
        $active = $this->seed('summaries-active@erpify.test', 'ACTIVE');
        $invited = $this->seed('summaries-invited@erpify.test', 'INVITED');
        $withdrawn = $this->seed('summaries-withdrawn@erpify.test', 'REVOKED');
        $this->seed('summaries-unasked@erpify.test', 'ACTIVE');

        $summaries = $this->summaries()->forIds([$active, $invited, $withdrawn]);

        $this->assertEqualsCanonicalizing([$active, $invited, $withdrawn], \array_keys($summaries));
        $this->assertSame(
            [
                'userId' => $active,
                'email' => 'summaries-active@erpify.test',
                'status' => 'ACTIVE',
            ],
            \get_object_vars($this->summaryOf($summaries, $active)),
        );
        $this->assertSame('INVITED', $this->summaryOf($summaries, $invited)->status);
        $this->assertSame('REVOKED', $this->summaryOf($summaries, $withdrawn)->status);
    }

    public function testAnIdWithNoIdentityIsAbsentRatherThanAnError(): void
    {
        $known = $this->seed('summaries-known@erpify.test', 'ACTIVE');

        $summaries = $this->summaries()->forIds([Uuid::generate(), $known]);

        $this->assertSame([$known], \array_keys($summaries));
    }

    /**
     * RFC 4122 hex is case-insensitive: an id spelled in upper case names the same identity, and the answer
     * is keyed by the id as stored.
     */
    public function testAnIdSpelledInUpperCaseStillMatches(): void
    {
        $known = $this->seed('summaries-cased@erpify.test', 'ACTIVE');

        $summaries = $this->summaries()->forIds([\strtoupper($known)]);

        $this->assertSame([$known], \array_keys($summaries));
    }

    public function testAnEmptyBatchAnswersNothing(): void
    {
        $this->assertSame([], $this->summaries()->forIds([]));
    }

    private function seed(string $email, string $status): string
    {
        $id = Uuid::generate();
        $this->connection->executeStatement('DELETE FROM identity_user WHERE email = :email', ['email' => $email]);
        $this->entityManager->persist(UserFixtureFactory::create($id, $email, 'seed-password', $status));
        $this->entityManager->flush();

        return $id;
    }

    /**
     * @param array<string, IdentitySummary> $summaries
     */
    private function summaryOf(array $summaries, string $id): IdentitySummary
    {
        $this->assertArrayHasKey($id, $summaries);

        return $summaries[$id];
    }

    private function summaries(): DbalIdentitySummaries
    {
        return new DbalIdentitySummaries($this->connection);
    }
}
