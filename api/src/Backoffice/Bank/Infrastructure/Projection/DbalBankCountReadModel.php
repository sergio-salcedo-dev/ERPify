<?php

declare(strict_types=1);

namespace Erpify\Backoffice\Bank\Infrastructure\Projection;

use Doctrine\DBAL\Connection;
use Erpify\Backoffice\Bank\Application\Projection\BankCountReadModel;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * {@link BankCountReadModel} on the organization's row of `bank_count` via the default DBAL
 * connection, so the write commits in the projection runner's transaction with the checkpoint advance.
 * That checkpoint is locked before the first total is touched, so two runs never write two organizations' rows in
 * opposite orders.
 */
#[AsAlias(BankCountReadModel::class)]
final readonly class DbalBankCountReadModel implements BankCountReadModel
{
    public function __construct(private Connection $connection)
    {
    }

    #[Override]
    public function increment(string $organizationId): void
    {
        $this->applyDelta($organizationId, 1);
    }

    #[Override]
    public function decrement(string $organizationId): void
    {
        $this->applyDelta($organizationId, -1);
    }

    #[Override]
    public function total(string $organizationId): int
    {
        $value = $this->connection->fetchOne(
            'SELECT total FROM bank_count WHERE organization_id = :organizationId',
            ['organizationId' => $organizationId],
        );

        return \is_numeric($value) ? (int) $value : 0;
    }

    #[Override]
    public function reset(): void
    {
        $this->connection->executeStatement('DELETE FROM bank_count');
    }

    private function applyDelta(string $organizationId, int $by): void
    {
        // Seed clamps to 0 so a first event that is a decrement (never happens in a consistent log:
        // a delete cannot precede its create) cannot seed a negative total.
        $this->connection->executeStatement(
            'INSERT INTO bank_count (organization_id, total, updated_at) VALUES (:organizationId, :seed, now()) '
            . 'ON CONFLICT (organization_id) DO UPDATE SET total = bank_count.total + :delta, updated_at = now()',
            ['organizationId' => $organizationId, 'seed' => \max(0, $by), 'delta' => $by],
        );
    }
}
