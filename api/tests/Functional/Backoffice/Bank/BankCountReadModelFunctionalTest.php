<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Backoffice\Bank;

use Doctrine\ORM\EntityManagerInterface;
use Erpify\Backoffice\Bank\Application\Projection\BankCountReadModel;
use Erpify\Backoffice\Bank\Infrastructure\Projection\DbalBankCountReadModel;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\SeatsAnOrganization;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * End-to-end checks for the singleton `bank_count` read model: increment/decrement maintain the running
 * total on the `id = 1` row and {@see DbalBankCountReadModel::reset()} empties it. Runs under a
 * transaction that is always rolled back (it clears the singleton first to get a deterministic baseline),
 * so the real total on the shared dev database is restored on rollback.
 *
 * @internal
 */
#[CoversClass(DbalBankCountReadModel::class)]
final class BankCountReadModelFunctionalTest extends KernelTestCase
{
    use SeatsAnOrganization;

    public function testIncrementDecrementTotalAndReset(): void
    {
        self::bootKernel();

        $readModel = self::getContainer()->get(BankCountReadModel::class);
        $this->assertInstanceOf(BankCountReadModel::class, $readModel);

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManagerInterface::class, $entityManager);

        $connection = $entityManager->getConnection();
        $connection->beginTransaction();

        try {
            $mine = $this->seatOrganization();
            $theirs = $this->seatOrganization(FixedTenantContext::OTHER_ORGANIZATION_ID);
            $readModel->reset();
            $this->enterOrganization($mine);
            $this->assertSame(0, $readModel->total($mine), 'an empty read model totals 0');

            $readModel->increment($mine);
            $readModel->increment($mine);
            $readModel->increment($theirs);
            $this->assertSame(2, $readModel->total($mine), 'two creations total 2');
            $this->assertSame(0, $readModel->total($theirs), 'the total of an organization that is not in context');
            $this->enterOrganization($theirs);
            $this->assertSame(1, $readModel->total($theirs), 'and are nothing to another organization');
            $this->enterOrganization($mine);

            $readModel->decrement($mine);
            $this->assertSame(1, $readModel->total($mine), 'a deletion brings the total back to 1');
            $this->enterOrganization($theirs);
            $this->assertSame(1, $readModel->total($theirs), 'and leaves the other total alone');

            $readModel->reset();
            $this->assertSame(0, $readModel->total($theirs), 'reset empties them all');
            $this->enterOrganization($mine);
            $this->assertSame(0, $readModel->total($mine), 'reset empties them all');
        } finally {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
        }
    }
}
