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
 * Reads the organization the log recorded with the account's events, which outlive its row. The question is whether an
 * account is another organization's, and the policy of the log would hide that very answer from the one in context: the
 * account would read as one nobody holds. So it reads on the sweep connection, for one operator's command.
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
