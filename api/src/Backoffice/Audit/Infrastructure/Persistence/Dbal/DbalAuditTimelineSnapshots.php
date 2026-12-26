<?php

declare(strict_types=1);

namespace Erpify\Backoffice\Audit\Infrastructure\Persistence\Dbal;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Erpify\Backoffice\Audit\Domain\Repository\AuditTimelineSnapshot;
use Erpify\Backoffice\Audit\Domain\Repository\AuditTimelineSnapshots;
use Erpify\Shared\Search\Domain\SearchCriteria;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Throwable;

/**
 * A snapshot is a `REPEATABLE READ, READ ONLY` transaction on a connection of its own. Its own, because the export
 * writes its audit row while the snapshot is open: on the shared connection that row would sit inside this
 * transaction, uncommitted until the last byte left and lost if the transfer broke.
 *
 * An open transaction holds back vacuum and a connection slot, and the transfer goes at the client's pace, so the
 * server ends it after {@see self::MAX_DURATION}.
 */
#[AsAlias(AuditTimelineSnapshots::class)]
final readonly class DbalAuditTimelineSnapshots implements AuditTimelineSnapshots
{
    private const string MAX_DURATION = '5min';

    public function __construct(
        private Connection $connection,
        private DbalAuditTimelineRepository $timeline,
    ) {
    }

    #[Override]
    public function open(SearchCriteria $criteria): AuditTimelineSnapshot
    {
        $dedicated = DriverManager::getConnection(
            $this->connection->getParams(),
            $this->connection->getConfiguration(),
        );

        try {
            $dedicated->beginTransaction();
            $dedicated->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            $dedicated->executeStatement(\sprintf("SET LOCAL transaction_timeout = '%s'", self::MAX_DURATION));
        } catch (Throwable $throwable) {
            $dedicated->close();

            throw $throwable;
        }

        return new DbalAuditTimelineSnapshot($dedicated, $this->timeline->readingFrom($dedicated), $criteria);
    }
}
