<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Backoffice\Bank;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Backoffice\Bank\Domain\Entity\Bank;
use Erpify\Backoffice\Bank\Infrastructure\Persistence\Doctrine\DoctrineBankRepository;
use Erpify\Shared\Search\Domain\SearchCriteria;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The bank repository over two organizations that hold a bank each, with the same name and the same code: whatever is
 * asked for one of them is answered from its own rows.
 *
 * @internal
 */
#[CoversClass(DoctrineBankRepository::class)]
final class DoctrineBankRepositoryFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;
    use SeatsAnOrganization;

    private Connection $connection;

    private DoctrineBankRepository $repository;

    private Bank $mine;

    private Bank $theirs;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = $this->service(Connection::class);
        $this->connection->beginTransaction();
        $this->repository = $this->service(DoctrineBankRepository::class);
        $this->mine = $this->bankOf($this->seatOrganization(Uuid::generate()));
        $this->theirs = $this->bankOf($this->seatOrganization(Uuid::generate()));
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
        $organizationId = $this->enterOrganization($this->mine->getOrganizationId());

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

    private function bankOf(string $organizationId): Bank
    {
        $bank = Bank::create(Uuid::generate(), $organizationId, 'Shared Name', 'SHARED');
        $this->repository->save($bank);
        $this->assertTrue($this->service(EntityManagerInterface::class)->contains($bank));

        return $bank;
    }
}
