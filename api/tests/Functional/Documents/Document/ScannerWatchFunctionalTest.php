<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Documents\Document;

use DateInterval;
use Erpify\Documents\Document\Application\Scanning\ScanDueDocuments;
use Erpify\Documents\Document\Application\Scanning\WatchScanner;
use Erpify\Documents\Document\Domain\Scanning\DocumentScanBacklog;
use Erpify\Documents\Document\Domain\Scanning\ScannerCondition;
use Erpify\Documents\Document\Domain\Scanning\StandingConditions;
use Erpify\Documents\Document\Domain\ScanPolicy;
use Erpify\Documents\Document\Infrastructure\Persistence\Doctrine\DbalDocumentScanBacklog;
use Erpify\Documents\Document\Infrastructure\Scanning\CachedStandingConditions;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Scanner\FakeMalwareScanner;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\PHPUnit\FreezeSystemClockExtension;
use Monolog\Handler\TestHandler;
use Monolog\LogRecord;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Clock as SymfonyClock;
use Symfony\Component\Clock\MockClock;

/**
 * The scan sweep as its workers run it: what one pass finds wrong with the scanner reaches the next one through the
 * database, whichever container runs it, and no document pays for it.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the whole sweep, its state and its clock
 */
#[CoversClass(ScanDueDocuments::class)]
#[CoversClass(WatchScanner::class)]
#[CoversClass(CachedStandingConditions::class)]
#[CoversClass(DbalDocumentScanBacklog::class)]
final class ScannerWatchFunctionalTest extends KernelTestCase
{
    use BuildsScanServices;
    use PlantsScannableDocuments;
    use SeatsAnOrganization;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->start();
    }

    protected function tearDown(): void
    {
        FakeMalwareScanner::reset();
        $this->forgetConditions();
        $this->discardScannableObjects();
        $this->emptyDocumentTables();
        FreezeSystemClockExtension::pin();
        parent::tearDown();
    }

    #[Test]
    public function aScannerThatStaysSilentWhileADocumentWaitsIsReportedWithinAFewPassesAndAgainWhenItAnswers(): void
    {
        $id = $this->fileScannableDocument('waiting');
        $before = $this->accounting($id);
        FakeMalwareScanner::goDown();

        // Each pass in a container of its own: nothing in memory or on its disk remembers the one before it.
        $this->passesUntilAConditionIsReported();
        $this->assertSame([], $this->reports());
        $this->sweep()->run();
        $this->sweep()->run();

        $this->assertSame(
            ['error: The malware scanner does not answer and documents wait for it.'],
            $this->reports(),
        );
        $this->assertSame(1, $this->log->getRecords()[0]->context['waiting'] ?? null);
        $this->assertSame($before, $this->accounting($id), 'an outage is counted against no document');

        FakeMalwareScanner::reset();
        $this->restartAfter(60);
        $this->assertSame(1, $this->sweep()->run());
        $this->assertSame('notice: The malware scanner answers again.', $this->reports()[1] ?? null);
    }

    #[Test]
    public function aDocumentIsStillScannedAndReadyWhileTheSignaturesAreStale(): void
    {
        $stale = $this->service(Clock::class)->now()
            ->sub(new DateInterval('PT' . (ScanPolicy::SIGNATURES_MAX_AGE_SECONDS + 1) . 'S'))
        ;
        FakeMalwareScanner::publishSignatures($stale);
        $this->passesUntilAConditionIsReported();
        $id = $this->fileScannableDocument('clean');

        $this->assertSame(1, $this->sweep()->run());

        $this->assertSame('ready', $this->scanRow($id)['state']);
        $this->assertSame(
            ['error: The malware signatures are stale or of an unknown age; scans still count.'],
            $this->reports(),
        );
    }

    #[Test]
    public function everyOrganizationsPromotedReceivedDocumentsAreCountedEvenWhileTheyBackOff(): void
    {
        $this->fileScannableDocument('due');
        $backingOff = $this->fileScannableDocument('backing off');
        $this->connection()->executeStatement(
            "UPDATE document SET next_scan_at = NOW() + INTERVAL '1 hour' WHERE id = CAST(:id AS UUID)",
            ['id' => $backingOff],
        );
        $this->fileUnpromotedDocument('not promoted');
        $other = $this->plantDocument(Uuid::generate(), organizationId: FixedTenantContext::OTHER_ORGANIZATION_ID);
        $this->connection()->executeStatement(
            'UPDATE document SET promoted_at = NOW() WHERE id = CAST(:id AS UUID)',
            ['id' => $other],
        );

        $this->assertSame(3, $this->service(DocumentScanBacklog::class)->waitingForAScan());
    }

    /**
     * @return list<bool|int|string>
     */
    private function accounting(string $documentId): array
    {
        $row = $this->scanRow($documentId);

        return [$row['state'], $row['epoch'], $row['attempts'], $row['outage']];
    }

    private function start(): void
    {
        $this->enterOrganization();
        FakeMalwareScanner::reset();
        $this->emptyDocumentTables();
        $this->forgetConditions();
        $this->log = new TestHandler();
    }

    /** The passes of the minutes a condition stands before it is reported; the next one is the one that reports it. */
    private function passesUntilAConditionIsReported(): void
    {
        for ($second = 0; $second < ScanPolicy::CONDITION_REPORTED_AFTER_SECONDS; $second += 60) {
            $this->sweep()->run();
            $this->restartAfter(60);
        }
    }

    private function restartAfter(int $seconds): void
    {
        $later = SystemClock::now()->add(new DateInterval('PT' . $seconds . 'S'));
        self::ensureKernelShutdown();
        self::bootKernel();
        $this->enterOrganization();
        SymfonyClock::set(new MockClock($later));
        SystemClock::set($this->service(Clock::class));
    }

    private function forgetConditions(): void
    {
        foreach (ScannerCondition::cases() as $condition) {
            $this->service(StandingConditions::class)->forget($condition);
        }
    }

    /**
     * @return list<string>
     */
    private function reports(): array
    {
        return \array_map(
            static fn (LogRecord $record): string => \strtolower($record->level->getName()) . ': ' . $record->message,
            \array_values($this->log->getRecords()),
        );
    }
}
