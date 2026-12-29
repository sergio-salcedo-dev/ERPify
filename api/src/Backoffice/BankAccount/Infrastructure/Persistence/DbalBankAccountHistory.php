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
    public function belongedTo(string $organizationId, string $bankAccountId): bool
    {
        return true === $this->connection->fetchOne(
            'SELECT EXISTS (SELECT 1 FROM event_store WHERE aggregate_id = CAST(:account AS UUID) '
            . 'AND aggregate_type = :type AND tenant_id = CAST(:organization AS UUID))',
            [
                'account' => $bankAccountId,
                'type' => BankAccountCreatedDomainEvent::aggregateType(),
                'organization' => $organizationId,
            ],
        );
    }
}
