<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Backoffice\Audit\Application\Export;

use DateTimeImmutable;
use Erpify\Backoffice\Audit\Application\Export\AuditTimelineCsv;
use Erpify\Backoffice\Audit\Application\Export\AuditTimelineExport;
use Erpify\Backoffice\Audit\Application\Export\CsvSeparator;
use Erpify\Backoffice\Audit\Application\Export\ExportAuditTimeline;
use Erpify\Backoffice\Audit\Domain\AuditTimelineEntry;
use Erpify\Backoffice\Audit\Domain\Exception\AuditExportTooLarge;
use Erpify\Backoffice\Audit\Domain\Exception\AuditExportTooSlow;
use Erpify\Shared\Audit\Application\AuditLogger;
use Erpify\Shared\Audit\Domain\AuditLevel;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Search\Domain\Filter;
use Erpify\Shared\Search\Domain\Filters;
use Erpify\Shared\Search\Domain\SearchCriteria;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\FailingAuditLogger;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\RecordingAuditLogger;
use Generator;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(ExportAuditTimeline::class)]
#[CoversClass(AuditTimelineExport::class)]
#[CoversClass(AuditExportTooLarge::class)]
#[CoversClass(AuditExportTooSlow::class)]
final class ExportAuditTimelineTest extends TestCase
{
    private const string READER = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b';

    private RecordingAuditLogger $audit;

    private TestHandler $log;

    protected function setUp(): void
    {
        $this->audit = new RecordingAuditLogger();
        $this->log = new TestHandler();
    }

    #[Test]
    public function theFileIsTheHeaderAndEveryRowAndItsDeclaredSizeIsExact(): void
    {
        $snapshots = InMemoryAuditTimelineSnapshots::of(
            AuditTimelineEntryMother::complete(),
            AuditTimelineEntryMother::withAction('LOGIN'),
        );
        $csv = new AuditTimelineCsv();

        $export = $this->export($snapshots);
        $sent = $this->send($export);

        $this->assertSame(
            $csv->header(CsvSeparator::Semicolon)
            . $csv->row(AuditTimelineEntryMother::complete(), CsvSeparator::Semicolon)
            . $csv->row(AuditTimelineEntryMother::withAction('LOGIN'), CsvSeparator::Semicolon),
            $sent,
        );
        $this->assertSame(\strlen($sent), $export->sizeBytes);
        $this->assertSame(2, $snapshots->walks, 'one walk to measure, one to send');
        $this->assertSame(1, $snapshots->closed);
        $this->assertSame(self::READER, $snapshots->openedBy);
        $this->assertSame((new FixedTenantContext())->organizationId(), $snapshots->askedFor);
    }

    #[Test]
    public function noMatchingRowIsAFileWithOnlyItsHeader(): void
    {
        $sent = $this->send($this->export(InMemoryAuditTimelineSnapshots::of()));

        $csv = new AuditTimelineCsv();
        $this->assertSame($csv->header(CsvSeparator::Semicolon), $sent);
        $this->assertSame(
            ['exported_filters' => [], 'exported_rows' => 0],
            $this->audit->records[0]['metadata'] ?? null,
        );
    }

    #[Test]
    public function theExportIsAuditedBeforeTheFirstByteWithFieldNamesAndNeverValues(): void
    {
        $person = '11111111-1111-7111-8111-111111111111';
        $snapshots = InMemoryAuditTimelineSnapshots::of(AuditTimelineEntryMother::complete());

        $this->export($snapshots, new SearchCriteria(filters: new Filters(
            Filter::eq('actorId', $person),
            Filter::in('level', ['change', 'security']),
        )));

        $this->assertSame(1, $snapshots->walks, 'audited before the walk that sends');
        $this->assertCount(1, $this->audit->records);
        $record = $this->audit->records[0];
        $this->assertSame('AUDIT_TRAIL_EXPORTED', $record['action']);
        $this->assertSame(AuditLevel::SECURITY, $record['level']);
        $this->assertNull($record['resource']);
        $this->assertSame(
            ['exported_filters' => ['actorId:eq', 'level:in'], 'exported_rows' => 1],
            $record['metadata'],
        );
    }

    #[Test]
    public function exactlyTheLargestExportIsServed(): void
    {
        $this->export($this->rows(ExportAuditTimeline::MAX_ROWS));

        $this->assertSame(50_000, $this->audit->records[0]['metadata']['exported_rows'] ?? null);
    }

    #[Test]
    public function oneRowPastTheLargestExportIsRefusedWithNoRowAndNoByte(): void
    {
        $produced = 0;
        $snapshots = $this->rows(ExportAuditTimeline::MAX_ROWS * 2, $produced);

        try {
            $this->export($snapshots);
            $this->fail('An export past the limit must be refused.');
        } catch (AuditExportTooLarge $auditExportTooLarge) {
            $this->assertSame('audit-export-too-large', $auditExportTooLarge->type());
            $this->assertSame(['maxRows' => 50_000], $auditExportTooLarge->context());
        }

        $this->assertSame(50_001, $produced, 'the walk stops at the first row past the limit');
        $this->assertSame([], $this->audit->records);
        $this->assertSame(1, $snapshots->closed);
    }

    #[Test]
    public function aMeasuringThatTakesTooLongIsRefusedWithNoRowAndNoByte(): void
    {
        $snapshots = $this->rows(10);
        $clock = new class () implements Clock {
            private int $reads = 0;

            #[Override]
            public function now(): DateTimeImmutable
            {
                return SystemClock::now()->modify(\sprintf('+%d seconds', 25 * $this->reads++));
            }
        };

        try {
            $this->export($snapshots, clock: $clock);
            $this->fail('An export that takes too long to measure must be refused.');
        } catch (AuditExportTooSlow $auditExportTooSlow) {
            $this->assertSame('audit-export-too-slow', $auditExportTooSlow->type());
        }

        $this->assertSame([], $this->audit->records);
        $this->assertSame(1, $snapshots->closed);
    }

    #[Test]
    public function theFileLeavesInPiecesWhileItIsRead(): void
    {
        $produced = 0;
        $export = $this->export($this->rows(5_000, $produced));
        $readBefore = [];
        $longest = 0;
        $export->sendTo(static function (string $bytes) use (&$produced, &$readBefore, &$longest): void {
            $readBefore[] = $produced;
            $longest = \max($longest, \strlen($bytes));
        });

        $this->assertGreaterThan(3, \count($readBefore));
        $this->assertCount(\count($readBefore) - 1, \array_filter(
            $readBefore,
            static fn (int $read): bool => $read < $produced,
        ), 'only the last piece leaves once everything is read');
        $this->assertLessThan(70_000, $longest);
    }

    #[Test]
    public function anExportThatCannotBeAuditedIsNotServed(): void
    {
        $snapshots = InMemoryAuditTimelineSnapshots::of(AuditTimelineEntryMother::complete());
        $refused = false;

        try {
            $this->export($snapshots, audit: new FailingAuditLogger());
        } catch (Throwable) {
            $refused = true;
        }

        $this->assertTrue($refused);
        $this->assertSame(1, $snapshots->closed);
    }

    #[Test]
    public function aFailureWhileSendingEndsTheBodyShortAndIsReported(): void
    {
        $snapshots = new InMemoryAuditTimelineSnapshots(static function (int $walk): Generator {
            yield AuditTimelineEntryMother::complete();

            if (2 === $walk) {
                throw new RuntimeException('the connection was lost');
            }

            yield AuditTimelineEntryMother::withAction('LOGIN');
        });

        $export = $this->export($snapshots);
        $sent = $this->send($export);

        $this->assertLessThan($export->sizeBytes, \strlen($sent));
        $this->assertSame(1, $snapshots->closed);
        $this->assertTrue($this->log->hasRecordThatContains('audit export', Level::Error));
    }

    private function export(
        InMemoryAuditTimelineSnapshots $snapshots,
        SearchCriteria $criteria = new SearchCriteria(),
        ?AuditLogger $audit = null,
        ?Clock $clock = null,
    ): AuditTimelineExport {
        $useCase = new ExportAuditTimeline(
            $snapshots,
            new AuditTimelineCsv(),
            $audit ?? $this->audit,
            $clock ?? new FixedClock(SystemClock::now()),
            new FixedTenantContext(),
            new Logger('test', [$this->log]),
        );

        return $useCase->open($criteria, CsvSeparator::Semicolon, self::READER);
    }

    private function send(AuditTimelineExport $export): string
    {
        $sent = '';
        $export->sendTo(static function (string $bytes) use (&$sent): void {
            $sent .= $bytes;
        });

        return $sent;
    }

    private function rows(int $count, int &$produced = 0): InMemoryAuditTimelineSnapshots
    {
        $entry = AuditTimelineEntryMother::withAction('LOGIN');

        return new InMemoryAuditTimelineSnapshots(
            /** @return Generator<int, AuditTimelineEntry> */
            static function () use ($entry, $count, &$produced): Generator {
                for ($row = 0; $row < $count; ++$row) {
                    ++$produced;

                    yield $entry;
                }
            },
        );
    }
}
