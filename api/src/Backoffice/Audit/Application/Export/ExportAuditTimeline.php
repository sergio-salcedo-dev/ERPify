<?php

declare(strict_types=1);

namespace Erpify\Backoffice\Audit\Application\Export;

use Erpify\Backoffice\Audit\Domain\Exception\AuditExportBusy;
use Erpify\Backoffice\Audit\Domain\Exception\AuditExportTooLarge;
use Erpify\Backoffice\Audit\Domain\Exception\AuditExportTooSlow;
use Erpify\Backoffice\Audit\Domain\Repository\AuditTimelineSnapshot;
use Erpify\Backoffice\Audit\Domain\Repository\AuditTimelineSnapshots;
use Erpify\Shared\Audit\Application\AuditLogger;
use Erpify\Shared\Audit\Domain\AuditLevel;
use Erpify\Shared\Audit\Domain\AuditMetadataKey;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Search\Domain\Filter;
use Erpify\Shared\Search\Domain\SearchCriteria;
use Erpify\Shared\Tenancy\Application\TenantContext;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Exports every timeline entry of the organization in context that a search matches as one CSV file.
 *
 * One snapshot is walked twice. The first walk renders the file only to measure it, so an invalid filter, a file past
 * {@see self::MAX_ROWS}, a database that fails and one that is too slow are all refusals, before any byte. The row
 * that records the export is written next, and an export that cannot be recorded is not served. The second walk sends
 * the same bytes; the size already declared is what lets a client tell a broken transfer from a whole file.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") each refusal is a type of its own
 */
final readonly class ExportAuditTimeline
{
    public const string AUDIT_ACTION = 'AUDIT_TRAIL_EXPORTED';

    public const int MAX_ROWS = 50_000;

    /** Longest the measuring may take: past it, too little of the snapshot's life is left to send the file. */
    public const int MAX_MEASURING_SECONDS = 60;

    private const int CHUNK_BYTES = 65_536;

    public function __construct(
        private AuditTimelineSnapshots $snapshots,
        private AuditTimelineCsv $csv,
        private AuditLogger $auditLogger,
        private Clock $clock,
        private TenantContext $tenant,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param string $exportedBy the id of the identity exporting
     *
     * @throws AuditExportBusy     when that identity, or the deployment, already has all the exports it may at once
     * @throws AuditExportTooLarge when more than {@see self::MAX_ROWS} entries match
     * @throws AuditExportTooSlow  when measuring takes longer than {@see self::MAX_MEASURING_SECONDS}
     */
    public function open(SearchCriteria $criteria, CsvSeparator $separator, string $exportedBy): AuditTimelineExport
    {
        $snapshot = $this->snapshots->open($this->tenant->organizationId(), $criteria, $exportedBy);

        try {
            [$rows, $sizeBytes] = $this->measure($snapshot, $separator);
            $this->auditLogger->log(self::AUDIT_ACTION, AuditLevel::SECURITY, metadata: [
                AuditMetadataKey::ExportedFilters->value => self::shapeOf($criteria),
                AuditMetadataKey::ExportedRows->value => $rows,
            ]);
        } catch (Throwable $throwable) {
            $snapshot->close();

            throw $throwable;
        }

        return new AuditTimelineExport(
            $sizeBytes,
            function (callable $emit) use ($snapshot, $separator): void {
                $this->send($snapshot, $separator, $emit);
            },
        );
    }

    /**
     * @return array{int, int} how many entries the file holds, and its size in bytes
     */
    private function measure(AuditTimelineSnapshot $snapshot, CsvSeparator $separator): array
    {
        $deadline = $this->clock->now()->modify(\sprintf('+%d seconds', self::MAX_MEASURING_SECONDS));
        $rows = 0;
        $sizeBytes = \strlen($this->csv->header($separator));

        foreach ($snapshot->entries() as $entry) {
            if (++$rows > self::MAX_ROWS) {
                throw AuditExportTooLarge::moreThan(self::MAX_ROWS);
            }

            if ($this->clock->now() > $deadline) {
                throw AuditExportTooSlow::create();
            }

            $sizeBytes += \strlen($this->csv->row($entry, $separator));
        }

        return [$rows, $sizeBytes];
    }

    /**
     * The status line has left by now, so a failure can only end the body short of its declared size.
     *
     * @param callable(string): void $emit
     */
    private function send(AuditTimelineSnapshot $snapshot, CsvSeparator $separator, callable $emit): void
    {
        try {
            $chunk = $this->csv->header($separator);

            foreach ($snapshot->entries() as $entry) {
                $chunk .= $this->csv->row($entry, $separator);

                if (\strlen($chunk) >= self::CHUNK_BYTES) {
                    $emit($chunk);
                    $chunk = '';
                }
            }

            $emit($chunk);
        } catch (Throwable $throwable) {
            $this->logger->error('An audit export ended before the whole file was sent.', ['exception' => $throwable]);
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
