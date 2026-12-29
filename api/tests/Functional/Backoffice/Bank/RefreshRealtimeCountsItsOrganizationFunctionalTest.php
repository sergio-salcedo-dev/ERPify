<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Backoffice\Bank;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Backoffice\Bank\Domain\Entity\Bank;
use Erpify\Backoffice\Bank\Infrastructure\Messenger\RefreshRealtimeOnBankChanged;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Behat\Support\Mercure\RecordingHub;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\Backoffice\BankAccount\PlantsLoggedBankAccounts;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Dig;
use Erpify\Tests\Unit\Backoffice\Bank\Domain\Event\Mother\BankUpdatedDomainEventMother;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The row the realtime handler publishes, composed as the application's role under the policies: a count asked for any
 * organization but the event's answers zero without an error, and every open list would show it.
 *
 * @internal
 */
#[CoversClass(RefreshRealtimeOnBankChanged::class)]
final class RefreshRealtimeCountsItsOrganizationFunctionalTest extends KernelTestCase
{
    use PlantsLoggedBankAccounts;
    use ResolvesContainerServices;
    use SeatsAnOrganization;

    private Connection $connection;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        RecordingHub::reset();
        $this->connection = $this->service(EntityManagerInterface::class)->getConnection();
        $this->enterOrganization();
        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->connection->rollBack();
        $this->forgetLoggedAccounts($this->connection);
        RecordingHub::reset();
        parent::tearDown();
    }

    #[Test]
    public function theCountIsOfTheOrganizationOfTheEvent(): void
    {
        $em = $this->service(EntityManagerInterface::class);
        $bankId = Uuid::generate();
        $em->persist(Bank::create($bankId, FixedTenantContext::ORGANIZATION_ID, 'Counted Bank', 'COUNTED'));
        $em->flush();
        $this->plantLoggedAccount($em, Uuid::generate(), FixedTenantContext::ORGANIZATION_ID, $bankId);

        // The delivery acts for another one, which must not decide whose row is told.
        $this->enterOrganization(FixedTenantContext::OTHER_ORGANIZATION_ID);
        $this->service(RefreshRealtimeOnBankChanged::class)->onBankUpdated(
            BankUpdatedDomainEventMother::create($bankId),
        );

        $updates = RecordingHub::updates();
        $this->assertCount(1, $updates);
        $published = \json_decode($updates[0]->getData(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($published);
        $this->assertSame(1, Dig::value($published, 'bank', 'accountCount'));
    }
}
