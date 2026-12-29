<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Infrastructure\Persistence\Doctrine;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Erpify\Documents\Document\Domain\DocumentState;
use Erpify\Documents\Document\Domain\Erasure\ErasureLimits;
use Erpify\Documents\Document\Domain\Exception\SeriesErasureStopped;
use Erpify\Documents\Document\Domain\Versioning\DocumentVersionSlots;
use Erpify\Shared\Uuid\Domain\Uuid;
use LogicException;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * The series mutex and the slot read over `document_series` and `document`, in plain DBAL: the series row is a lock and
 * nothing else — no head pointer, no count, no column a transition must remember to move — so it is not an entity.
 *
 * The row is inserted with the first version of its series ({@see open()}, from the document repository's insert),
 * and `document.series_id` references it, so every series a take can name has a row to lock.
 *
 * The slot read is one recursive query down `predecessor_id`, served by its foreign key's index. `UNION` rather
 * than `UNION ALL` stops on a repeated row, so even a corrupted link could not make it loop; the links themselves
 * cannot close a cycle, since a predecessor exists before its successor and neither column is ever updated.
 */
#[AsAlias(DocumentVersionSlots::class)]
final readonly class DbalDocumentVersionSlots implements DocumentVersionSlots
{
    /** The SQLSTATE PostgreSQL answers when `lock_timeout` expires. */
    private const string LOCK_NOT_AVAILABLE = '55P03';

    public function __construct(
        private Connection $connection,
    ) {
    }

    #[Override]
    public function lockSeries(string $organizationId, string $seriesId): bool
    {
        Uuid::ensure($seriesId);
        RequiresActiveTransaction::ensure($this->connection, 'Locking a document series');

        $row = $this->connection->fetchAssociative(
            'SELECT closed_at IS NULL AS open FROM document_series '
            . 'WHERE id = CAST(:id AS UUID) AND document_series.organization_id = :organization_id FOR UPDATE',
            ['id' => \strtolower($seriesId), 'organization_id' => $organizationId],
        );

        if (false === $row) {
            throw new LogicException('A document names a series that has no row to lock.');
        }

        return (bool) ($row['open'] ?? false);
    }

    #[Override]
    public function closeSeries(string $organizationId, string $seriesId): bool
    {
        return 0 < $this->stampSeries($organizationId, $seriesId, 'NOW()', 'closed_at IS NULL');
    }

    #[Override]
    public function reopenSeries(string $organizationId, string $seriesId): void
    {
        $this->stampSeries($organizationId, $seriesId, 'NULL', 'closed_at IS NOT NULL');
    }

    /**
     * One statement, no series lock beyond the row lock the `UPDATE` itself takes, in a transaction of its own and
     * refused inside another for that reason. Its wait for a take holding the row is bounded as a lock of the erasure
     * transaction is, because the time limit of the request is derived from that bound. The predicate makes a repeat
     * change nothing and tells the caller whether it was the one that did.
     *
     * @param 'NOW()'|'NULL' $closedAt
     */
    private function stampSeries(string $organizationId, string $seriesId, string $closedAt, string $unless): int
    {
        Uuid::ensure($seriesId);

        if ($this->connection->isTransactionActive()) {
            throw new LogicException('Closing or reopening a document series must not run inside a transaction.');
        }

        try {
            return $this->connection->transactional(
                static function (Connection $connection) use (
                    $organizationId,
                    $seriesId,
                    $closedAt,
                    $unless,
                ): int {
                    // `set_config(..., true)` is `SET LOCAL`: it ends with the transaction and leaks into no other one.
                    $connection->fetchOne(
                        "SELECT set_config('lock_timeout', :lock, true)",
                        ['lock' => ErasureLimits::LOCK_TIMEOUT_MILLISECONDS . 'ms'],
                    );

                    return (int) $connection->executeStatement(
                        \sprintf(
                            'UPDATE document_series SET closed_at = %s '
                            . 'WHERE id = CAST(:id AS UUID) AND organization_id = :organization_id AND %s',
                            $closedAt,
                            $unless,
                        ),
                        ['id' => \strtolower($seriesId), 'organization_id' => $organizationId],
                    );
                },
            );
        } catch (DriverException $driverException) {
            throw self::LOCK_NOT_AVAILABLE === $driverException->getSQLState()
                ? SeriesErasureStopped::because($driverException)
                : $driverException;
        }
    }

    #[Override]
    public function isSlotHeld(string $organizationId, string $predecessorId, ?string $exceptId = null): bool
    {
        Uuid::ensure($predecessorId);

        if (null !== $exceptId) {
            Uuid::ensure($exceptId);
        }

        return false !== $this->connection->fetchOne(
            'WITH RECURSIVE below (id, state) AS ('
            . 'SELECT d.id, d.state FROM document d WHERE d.predecessor_id = CAST(:id AS UUID) '
            . 'AND d.organization_id = :organization_id '
            . 'UNION '
            . 'SELECT d.id, d.state FROM document d JOIN below b ON d.predecessor_id = b.id '
            . 'WHERE d.organization_id = :organization_id'
            . ') SELECT 1 FROM below WHERE state IN (:live) '
            . 'AND (CAST(:except AS UUID) IS NULL OR id <> CAST(:except AS UUID)) '
            . 'LIMIT 1',
            [
                'id' => \strtolower($predecessorId),
                'organization_id' => $organizationId,
                'except' => null === $exceptId ? null : \strtolower($exceptId),
                'live' => \array_map(
                    static fn (DocumentState $state): string => $state->value,
                    DocumentState::slotHolders(),
                ),
            ],
            ['live' => ArrayParameterType::STRING],
        );
    }

    #[Override]
    public function isSeriesClosed(string $organizationId, string $seriesId): bool
    {
        Uuid::ensure($seriesId);

        return false !== $this->connection->fetchOne(
            'SELECT 1 FROM document_series WHERE id = CAST(:id AS UUID) AND organization_id = :organization_id '
            . 'AND closed_at IS NOT NULL',
            ['id' => \strtolower($seriesId), 'organization_id' => $organizationId],
        );
    }

    /**
     * Inserts the row of a new series, in the transaction that files its first version and before the document row
     * that references it. A first version locks nothing here: its series is invisible until that transaction commits.
     */
    public function open(string $organizationId, string $seriesId): void
    {
        Uuid::ensure($seriesId);
        RequiresActiveTransaction::ensure($this->connection, 'Opening a document series');

        $this->connection->executeStatement(
            'INSERT INTO document_series (id, organization_id, created_at) '
            . 'VALUES (CAST(:id AS UUID), CAST(:organization_id AS UUID), NOW())',
            ['id' => \strtolower($seriesId), 'organization_id' => $organizationId],
        );
    }
}
