<?php

declare(strict_types=1);

namespace Erpify\Backoffice\BankAccount\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Erpify\Backoffice\BankAccount\Application\BankAccountHistory;
use Erpify\Backoffice\BankAccount\Domain\Event\BankAccountCreatedDomainEvent;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Reads the organization the log recorded with the account's events, which outlive its row. It is asked by an
 * operator's command, before anybody is in context, so it reads on the sweep connection: the application's own shows
 * nobody the events of an organization, and "no such account" would then be the answer for every one.
 */
#[AsAlias(BankAccountHistory::class)]
final readonly class DbalBankAccountHistory implements BankAccountHistory
{
    public function __construct(
        #[Autowire(service: 'doctrine.dbal.sweep_connection')]
        private Connection $sweepConnection,
    ) {
    }

    #[Override]
    public function organizationOf(string $bankAccountId): ?string
    {
        $organizationId = $this->sweepConnection->fetchOne(
            'SELECT tenant_id FROM event_store WHERE aggregate_id = CAST(:account AS UUID) '
            . 'AND aggregate_type = :type ORDER BY sequence LIMIT 1',
            ['account' => $bankAccountId, 'type' => BankAccountCreatedDomainEvent::aggregateType()],
        );

        return \is_string($organizationId) ? $organizationId : null;
    }
}
