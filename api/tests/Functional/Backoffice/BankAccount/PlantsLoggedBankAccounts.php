<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Backoffice\BankAccount;

use Doctrine\ORM\EntityManagerInterface;
use Erpify\Backoffice\BankAccount\Domain\BankAccountDetails;
use Erpify\Backoffice\BankAccount\Domain\Entity\BankAccount;
use Erpify\Shared\Event\Application\EventStore;

/** Plants an account with its events in the log, as the use case that creates one leaves it. */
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

        $log = self::getContainer()->get(EventStore::class);
        $this->assertInstanceOf(EventStore::class, $log);

        foreach ($account->pullDomainEvents() as $event) {
            $log->append($event);
        }
    }
}
