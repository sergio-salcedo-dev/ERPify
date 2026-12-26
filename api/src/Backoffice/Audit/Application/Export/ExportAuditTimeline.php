<?php

declare(strict_types=1);

namespace Erpify\Backoffice\Audit\Application\Export;

use Erpify\Backoffice\Audit\Domain\Exception\AuditExportTooLarge;
use Erpify\Backoffice\Audit\Domain\Repository\AuditTimelineSnapshot;
use Erpify\Backoffice\Audit\Domain\Repository\AuditTimelineSnapshots;
use Erpify\Shared\Audit\Application\AuditLogger;
use Erpify\Shared\Audit\Domain\AuditLevel;
use Erpify\Shared\Audit\Domain\AuditMetadataKey;
use Erpify\Shared\Search\Domain\Filter;
use Erpify\Shared\Search\Domain\SearchCriteria;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Exports every timeline entry a search matches as one CSV file.
 *
 * One snapshot is walked twice. The first walk renders the file only to measure it, so an invalid filter, a file past
 * {@see self::MAX_ROWS} and a database failure are all refusals, before any byte. The row that records the export is
 * written next, and an export that cannot be recorded is not served. The second walk sends the same bytes; the size
 * already declared is what lets a client tell a broken transfer from a whole file.
 */
final readonly class ExportAuditTimeline
{
    public const string AUDIT_ACTION = 'AUDIT_TRAIL_EXPORTED';

    public const int MAX_ROWS = 50_000;

    private const int CHUNK_BYTES = 65_536;

    public function __construct(
        private AuditTimelineSnapshots $snapshots,
        private AuditTimelineCsv $csv,
        private AuditLogger $auditLogger,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @throws AuditExportTooLarge when more than {@see self::MAX_ROWS} entries match
     */
    public function open(SearchCriteria $criteria): AuditTimelineExport
    {
        $snapshot = $this->snapshots->open($criteria);

        try {
            [$rows, $sizeBytes] = $this->measure($snapshot);
            $this->auditLogger->log(self::AUDIT_ACTION, AuditLevel::SECURITY, metadata: [
                AuditMetadataKey::Filters->value => self::shapeOf($criteria),
                AuditMetadataKey::ExportedRows->value => $rows,
            ]);
        } catch (Throwable $throwable) {
            $snapshot->close();

            throw $throwable;
        }

        return new AuditTimelineExport(
            $sizeBytes,
            fn (callable $emit): bool => $this->send($snapshot, $emit),
        );
    }

    /**
     * @return array{int, int} how many entries the file holds, and its size in bytes
     */
    private function measure(AuditTimelineSnapshot $snapshot): array
    {
        $rows = 0;
        $sizeBytes = \strlen($this->csv->header());

        foreach ($snapshot->entries() as $entry) {
            if (++$rows > self::MAX_ROWS) {
                throw AuditExportTooLarge::moreThan(self::MAX_ROWS);
            }

            $sizeBytes += \strlen($this->csv->row($entry));
        }

        return [$rows, $sizeBytes];
    }

    /**
     * The status line has left by now, so a failure can only end the body short of its declared size.
     *
     * @param callable(string): void $emit
     */
    private function send(AuditTimelineSnapshot $snapshot, callable $emit): bool
    {
        try {
            $chunk = $this->csv->header();

            foreach ($snapshot->entries() as $entry) {
                $chunk .= $this->csv->row($entry);

                if (\strlen($chunk) >= self::CHUNK_BYTES) {
                    $emit($chunk);
                    $chunk = '';
                }
            }

            $emit($chunk);

            return true;
        } catch (Throwable $throwable) {
            $this->logger->error('An audit export ended before the whole file was sent.', ['exception' => $throwable]);

            return false;
        } finally {
            $snapshot->close();
        }
    }

    /**
     * What was filtered by, never for what: a filter value can be a person's id, and no erasure rewrites `metadata`.
     *
     * @return list<string>
     */
    private static function shapeOf(SearchCriteria $criteria): array
    {
        return \array_map(
            static fn (Filter $filter): string => $filter->field . ':' . $filter->operator->value,
            $criteria->filters->all(),
        );
    }
}
