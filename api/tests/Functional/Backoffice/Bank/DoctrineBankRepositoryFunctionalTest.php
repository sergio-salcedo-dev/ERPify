<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Backoffice\Bank;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Backoffice\Bank\Domain\Entity\Bank;
use Erpify\Backoffice\Bank\Infrastructure\Persistence\Doctrine\DoctrineBankRepository;
use Erpify\Organization\Organization\Domain\Entity\Organization;
use Erpify\Shared\Search\Domain\SearchCriteria;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\AsciiUpperTextFieldNormalizer;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\DoctrineSearchEngine;
use Erpify\Shared\Search\Infrastructure\Persistence\Doctrine\NormalizedTextFieldNormalizer;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The bank repository over two organizations that hold a bank each, with the same name and the same code: whatever is
 * asked for one of them is answered from its own rows.
 *
 * It runs as the owner of the database, whom no policy holds, so what it proves is the repository's own predicate:
 * as the application's role a query that lost it would be answered by the policy and pass.
 *
 * @internal
 */
#[CoversClass(DoctrineBankRepository::class)]
final class DoctrineBankRepositoryFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;

    private EntityManagerInterface $entityManager;

    private Connection $connection;

    private DoctrineBankRepository $repository;

    private Bank $mine;

    private Bank $theirs;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = OwnerConnection::entityManagerBeside($this->service(EntityManagerInterface::class));
        $this->connection = $this->entityManager->getConnection();
        $this->connection->beginTransaction();
        $this->repository = new DoctrineBankRepository(
            $this->entityManager,
            $this->service(DoctrineSearchEngine::class),
            new NormalizedTextFieldNormalizer(),
            new AsciiUpperTextFieldNormalizer(),
        );
        $this->mine = $this->bankOf('Mine');
        $this->theirs = $this->bankOf('Theirs');
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
        parent::tearDown();
    }

    #[Test]
    public function aBankIsFoundByItsOwnOrganizationAndByNoOther(): void
    {
        $id = self::idOf($this->mine);

        $this->assertSame($this->mine, $this->repository->findById($this->mine->getOrganizationId(), $id));
        $this->assertNull($this->repository->findById($this->theirs->getOrganizationId(), $id));
        $this->assertNull($this->repository->findByIdForUpdate($this->theirs->getOrganizationId(), $id));
    }

    #[Test]
    public function aBankLockedForUpdateIsReadAgain(): void
    {
        $this->connection->update('bank', ['name' => 'Renamed elsewhere'], ['id' => self::idOf($this->mine)]);
        $this->assertSame('Shared Name', $this->mine->getName(), 'the premise: the instance held is stale');

        $locked = $this->repository->findByIdForUpdate($this->mine->getOrganizationId(), self::idOf($this->mine));

        $this->assertSame('Renamed elsewhere', $locked?->getName());
    }

    #[Test]
    public function aListHoldsTheBanksOfItsOrganizationAlone(): void
    {
        $organizationId = $this->mine->getOrganizationId();
        $this->service(ScopedTenantContext::class)->enter($organizationId);

        $page = $this->repository->search($organizationId, new SearchCriteria(sort: 'name'));

        $this->assertSame([$this->mine], [...$page->items]);
    }

    #[Test]
    public function aRemovedBankIsGoneAndItsNamesakeStays(): void
    {
        $id = self::idOf($this->mine);

        $this->repository->remove($this->mine);

        $this->assertNull($this->repository->findById($this->mine->getOrganizationId(), $id));
        $this->assertSame(
            $this->theirs,
            $this->repository->findById($this->theirs->getOrganizationId(), self::idOf($this->theirs)),
        );
    }

    private static function idOf(Bank $bank): string
    {
        $id = $bank->getId();
        self::assertNotNull($id);

        return $id;
    }

    private function bankOf(string $organizationName): Bank
    {
        $organizationId = Uuid::generate();
        $this->entityManager->persist(Organization::provision($organizationId, $organizationName));
        $this->entityManager->flush();

        $bank = Bank::create(Uuid::generate(), $organizationId, 'Shared Name', 'SHARED');
        $this->repository->save($bank);
        $this->assertTrue($this->entityManager->contains($bank));

        return $bank;
    }
}
