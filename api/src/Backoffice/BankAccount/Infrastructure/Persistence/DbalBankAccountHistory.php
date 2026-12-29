<?php

declare(strict_types=1);

namespace Erpify\Backoffice\BankAccount\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Erpify\Backoffice\BankAccount\Application\BankAccountHistory;
use Erpify\Backoffice\BankAccount\Domain\Event\BankAccountCreatedDomainEvent;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * Reads the organization the log recorded with the account's events, which outlive its row.
 */
#[AsAlias(BankAccountHistory::class)]
final readonly class DbalBankAccountHistory implements BankAccountHistory
{
    public function __construct(private Connection $connection)
    {
    }

    #[Override]
    public function organizationOf(string $bankAccountId): ?string
    {
        $organizationId = $this->connection->fetchOne(
            'SELECT tenant_id FROM event_store WHERE aggregate_id = CAST(:account AS UUID) '
            . 'AND aggregate_type = :type ORDER BY sequence LIMIT 1',
            ['account' => $bankAccountId, 'type' => BankAccountCreatedDomainEvent::aggregateType()],
        );

        return \is_string($organizationId) ? $organizationId : null;
    }
}
