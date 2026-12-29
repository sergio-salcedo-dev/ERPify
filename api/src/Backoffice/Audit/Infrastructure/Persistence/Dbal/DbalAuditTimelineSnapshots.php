<?php

declare(strict_types=1);

namespace Erpify\Backoffice\Audit\Infrastructure\Persistence\Dbal;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Erpify\Backoffice\Audit\Domain\Exception\AuditExportBusy;
use Erpify\Backoffice\Audit\Domain\Repository\AuditTimelineSnapshot;
use Erpify\Backoffice\Audit\Domain\Repository\AuditTimelineSnapshots;
use Erpify\Shared\Http\Infrastructure\Upload\RequestTimeLimit;
use Erpify\Shared\Search\Domain\SearchCriteria;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Throwable;

/**
 * A snapshot is a `REPEATABLE READ, READ ONLY` transaction on a connection of its own. Its own, because the export
 * writes its audit row while the snapshot is open: on the shared connection that row would sit inside this
 * transaction, uncommitted until the last byte left and lost if the transfer broke. It carries the configuration of the
 * shared one, and with it the middleware that tells the row-level security policies whose rows these are.
 *
 * An open transaction holds back vacuum and a connection slot, and the transfer goes at the client's pace, so the
 * server ends it after {@see self::MAX_SECONDS}, and any one statement after {@see self::STATEMENT_SECONDS}. Both
 * arrive as an exception, which is a refusal while the rows are being measured.
 *
 * The places are transaction-scoped advisory locks taken inside that transaction, so whatever ends it gives them
 * back: one per identity, one per organization, and one of {@see self::MAX_CONCURRENT}. They are tried and never
 * waited for. An organization holds one, so it alone can never keep the others from exporting.
 */
#[AsAlias(AuditTimelineSnapshots::class)]
final readonly class DbalAuditTimelineSnapshots implements AuditTimelineSnapshots
{
    public const int MAX_SECONDS = 300;

    public const int STATEMENT_SECONDS = 30;

    public const int MAX_CONCURRENT = 2;

    private const string IDENTITY = 'audit.export.identity:';

    private const string ORGANIZATION = 'audit.export.organization:';

    private const string PLACE = 'audit.export.place:';

    public function __construct(
        private Connection $connection,
        private DbalAuditTimelineRepository $timeline,
        private RequestTimeLimit $timeLimit,
        private int $maxMilliseconds = self::MAX_SECONDS * 1_000,
        private int $statementMilliseconds = self::STATEMENT_SECONDS * 1_000,
    ) {
    }

    #[Override]
    public function open(string $organizationId, SearchCriteria $criteria, string $openedBy): AuditTimelineSnapshot
    {
        $dedicated = DriverManager::getConnection(
            $this->connection->getParams(),
            $this->connection->getConfiguration(),
        );

        try {
            $dedicated->beginTransaction();
            $dedicated->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            $dedicated->executeStatement(\sprintf('SET LOCAL transaction_timeout = %d', $this->maxMilliseconds));
            $dedicated->executeStatement(\sprintf('SET LOCAL statement_timeout = %d', $this->statementMilliseconds));
            $this->takePlaces($dedicated, $openedBy, $organizationId);
        } catch (Throwable $throwable) {
            $dedicated->close();

            throw $throwable;
        }

        return new DbalAuditTimelineSnapshot(
            $dedicated,
            $this->timeline->overSnapshotOf($dedicated),
            $organizationId,
            $criteria,
            $this->timeLimit,
        );
    }

    private function takePlaces(Connection $dedicated, string $openedBy, string $organizationId): void
    {
        if (!$this->tryLock($dedicated, self::IDENTITY . \strtolower($openedBy))) {
            throw AuditExportBusy::forIdentity();
        }

        if (!$this->tryLock($dedicated, self::ORGANIZATION . \strtolower($organizationId))) {
            throw AuditExportBusy::forOrganization();
        }

        for ($place = 0; $place < self::MAX_CONCURRENT; ++$place) {
            if ($this->tryLock($dedicated, self::PLACE . $place)) {
                return;
            }
        }

        throw AuditExportBusy::forEveryone();
    }

    private function tryLock(Connection $dedicated, string $name): bool
    {
        return true === $dedicated->fetchOne(
            'SELECT pg_try_advisory_xact_lock(hashtextextended(:name, 0))',
            ['name' => $name],
        );
    }
}
