<?php

declare(strict_types=1);

namespace Erpify\Backoffice\Bank\Infrastructure\Projection;

use Doctrine\DBAL\Connection;
use Erpify\Backoffice\Bank\Application\Projection\BankCountReadModel;
use Erpify\Shared\Tenancy\Infrastructure\Dbal\RowSecurityOrganization;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * {@link BankCountReadModel} on the organization's row of `bank_count` via the default DBAL
 * connection, so the write commits in the projection runner's transaction with the checkpoint advance.
 * That checkpoint is locked before the first total is touched, so two runs never write two organizations' rows in
 * opposite orders.
 *
 * The projector's writes run on the rows of the organization the event names, whoever the unit of work acts for. The
 * runner folds every organization's events in the transaction of whichever message triggered it, a sign-in's
 * included, where the unit acts for another organization or for none and the row-level security of `bank_count` would
 * refuse the write. A connection of its own would neither see that transaction's rows nor be able to wait for its
 * locks. {@see total()} is a read of the organization in context and gets no such help: asked for another's, it
 * finds no row.
 */
#[AsAlias(BankCountReadModel::class)]
final readonly class DbalBankCountReadModel implements BankCountReadModel
{
    public function __construct(
        private Connection $connection,
        private RowSecurityOrganization $rowSecurity,
    ) {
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
        // The foreign key makes this every organization a row can belong to.
        foreach ($this->connection->fetchFirstColumn('SELECT id FROM organization') as $organizationId) {
            if (\is_string($organizationId)) {
                $this->execute(
                    $organizationId,
                    'DELETE FROM bank_count WHERE organization_id = :organizationId',
                );
            }
        }
    }

    private function applyDelta(string $organizationId, int $by): void
    {
        // Seed clamps to 0 so a first event that is a decrement (never happens in a consistent log:
        // a delete cannot precede its create) cannot seed a negative total.
        $this->execute(
            $organizationId,
            'INSERT INTO bank_count (organization_id, total, updated_at) VALUES (:organizationId, :seed, now()) '
            . 'ON CONFLICT (organization_id) DO UPDATE SET total = bank_count.total + :delta, updated_at = now()',
            ['seed' => \max(0, $by), 'delta' => $by],
        );
    }

    /**
     * @param array<string, int> $parameters
     */
    private function execute(string $organizationId, string $sql, array $parameters = []): void
    {
        $this->rowSecurity->actingFor(
            $organizationId,
            fn (): int|string => $this->connection->executeStatement(
                $sql,
                ['organizationId' => $organizationId, ...$parameters],
            ),
        );
    }
}
