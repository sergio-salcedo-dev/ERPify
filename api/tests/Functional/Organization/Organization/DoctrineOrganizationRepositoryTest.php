<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Organization\Organization;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Organization\Organization\Domain\Entity\Organization;
use Erpify\Organization\Organization\Infrastructure\Persistence\Doctrine\DoctrineOrganizationRepository;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Support\Database\OwnerConnection;
use LogicException;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Proves the adapter against REAL Postgres: an organization round-trips through `save`/`findById`, and
 * `findTheOnlyOne` returns the single provisioned organization (or null before bootstrap).
 *
 * Each test runs inside a transaction that truncates the organization graph and always rolls back (shared
 * dev DB).
 *
 * @internal
 */
#[CoversClass(DoctrineOrganizationRepository::class)]
final class DoctrineOrganizationRepositoryTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private DoctrineOrganizationRepository $repository;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->entityManager = $entityManager;
        $this->connection = $entityManager->getConnection();

        $this->repository = new DoctrineOrganizationRepository($entityManager);
    }

    public function testSaveThenFindByIdRoundTrips(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $organization = Organization::provision(Uuid::generate(), 'ACME Corp');
            $id = $organization->getId();
            $this->assertNotNull($id);

            $this->repository->save($organization);
            $this->entityManager->clear();

            $found = $this->repository->findById($id);
            $this->assertInstanceOf(Organization::class, $found);
            $this->assertSame('ACME Corp', $found->name());
        });
    }

    public function testFindTheOnlyOneReturnsNullBeforeBootstrapAndTheOrganizationAfter(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $this->assertNotInstanceOf(Organization::class, $this->repository->findTheOnlyOne());

            $this->repository->save(Organization::provision(Uuid::generate(), 'ACME Corp'));
            $this->entityManager->clear();

            $found = $this->repository->findTheOnlyOne();
            $this->assertInstanceOf(Organization::class, $found);
            $this->assertSame('ACME Corp', $found->name());
        });
    }

    public function testNoneOfTwoOrganizationsIsTheOnlyOne(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $this->repository->save(Organization::provision(Uuid::generate(), 'ACME Corp'));
            $this->repository->save(Organization::provision(Uuid::generate(), 'Other Corp'));

            $this->assertEqualsCanonicalizing(['ACME Corp', 'Other Corp'], $this->repository->names());
            $this->expectException(LogicException::class);

            $this->repository->findTheOnlyOne();
        });
    }

    /** A statement that finds nothing locks nothing, and the caller would go on as if everybody else waited for it. */
    public function testAnOrganizationThatIsNotThereIsNotHeld(): void
    {
        $this->inRolledBackTransaction(function (): void {
            $this->expectException(LogicException::class);
            $this->expectExceptionMessageIsOrContains('is not there');

            $this->repository->hold(Uuid::generate());
        });
    }

    public function testAnOrganizationIsNotHeldOutsideATransaction(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessageIsOrContains('called outside');

        $this->repository->hold(Uuid::generate());
    }

    /**
     * @param callable(): void $testBody
     */
    private function inRolledBackTransaction(callable $testBody): void
    {
        $this->connection->beginTransaction();

        try {
            OwnerConnection::beside($this->connection)
                ->executeStatement('TRUNCATE membership, organization CASCADE')
            ;
            $testBody();
        } finally {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
        }
    }
}
