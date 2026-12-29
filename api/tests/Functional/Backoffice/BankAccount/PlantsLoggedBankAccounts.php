<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Backoffice\BankAccount;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Backoffice\BankAccount\Domain\BankAccountDetails;
use Erpify\Backoffice\BankAccount\Domain\Entity\BankAccount;
use Erpify\Backoffice\BankAccount\Domain\Event\BankAccountCreatedDomainEvent;
use Erpify\Shared\Event\Application\DomainEventSerializer;
use Erpify\Shared\Event\Infrastructure\Persistence\DbalEventStore;
use Erpify\Tests\Support\Database\OwnerConnection;

/**
 * Plants an account with its events in the log, as the use case that creates one leaves it. The events are committed,
 * because whoever asks the log about an account does it in a session of its own; the test forgets them when it ends.
 */
trait PlantsLoggedBankAccounts
{
    private function plantLoggedAccount(
        EntityManagerInterface $em,
        string $accountId,
        string $organizationId,
        string $bankId,
    ): void {
        $account = BankAccount::create(
            $accountId,
            $organizationId,
            $bankId,
            new BankAccountDetails('Juan Pérez', 'ES9121000418450200051332'),
        );
        $em->persist($account);
        $em->flush();

        $serializer = self::getContainer()->get(DomainEventSerializer::class);
        $this->assertInstanceOf(DomainEventSerializer::class, $serializer);
        $log = new DbalEventStore(OwnerConnection::beside($em->getConnection()), $serializer, $this->rowSecurity());

        foreach ($account->pullDomainEvents() as $event) {
            $log->append($event);
        }
    }

    private function forgetLoggedAccounts(Connection $connection): void
    {
        OwnerConnection::beside($connection)->executeStatement(
            'DELETE FROM event_store WHERE aggregate_type = ?',
            [BankAccountCreatedDomainEvent::aggregateType()],
        );
    }
}
