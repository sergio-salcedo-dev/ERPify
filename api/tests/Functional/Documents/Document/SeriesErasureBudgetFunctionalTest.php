<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Documents\Document;

use Erpify\Documents\Document\Application\Erasure\ApplyErasure;
use Erpify\Documents\Document\Application\Erasure\EraseDocument;
use Erpify\Documents\Document\Application\Erasure\ErasureLedger;
use Erpify\Documents\Document\Application\Erasure\SeriesErasure;
use Erpify\Documents\Document\Domain\DocumentState;
use Erpify\Documents\Document\Domain\Erasure\ErasureLimits;
use Erpify\Documents\Document\Domain\Erasure\ErasureReason;
use Erpify\Documents\Document\Domain\Exception\ErasureLedgerUnavailable;
use Erpify\Documents\Document\Domain\Exception\SeriesErasureStopped;
use Erpify\Documents\Document\Domain\Repository\DocumentRepository;
use Erpify\Documents\Document\Domain\Repository\DocumentSeriesRepository;
use Erpify\Documents\Document\Domain\Versioning\DocumentVersionSlots;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Tenancy\Application\TenantContext;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Erasure\FakeErasureLedger;
use Erpify\Tests\Double\Erasure\SlowClosingVersionSlots;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The time a series erasure may go on starting versions, against real Postgres and a ledger whose writes take time on
 * the application's clock: what a run that spends it leaves behind, and that repeating it always ends.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the real use case assembled over a closing that waits
 */
#[CoversClass(EraseDocument::class)]
#[CoversClass(SeriesErasure::class)]
final class SeriesErasureBudgetFunctionalTest extends KernelTestCase
{
    use PlantsVersionSeries;
    use ResolvesContainerServices;
    use SeatsAnOrganization;

    /** A write within the ledger's own bound: one leaves the budget unspent and two spend it. */
    private const int HALF_THE_BUDGET = 8;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->enterOrganization();
        FakeErasureLedger::reset();
        $this->emptyDocumentTables();
    }

    protected function tearDown(): void
    {
        FakeErasureLedger::reset();
        $this->emptyDocumentTables();

        parent::tearDown();
    }

    #[Test]
    public function aSeriesErasureStopsStartingVersionsOnceItsBudgetIsSpentAndARepeatFinishes(): void
    {
        $first = $this->plantVersion(DocumentState::Ready);
        $second = $this->plantVersion(DocumentState::Ready, $first);
        $third = $this->plantVersion(DocumentState::Ready, $second);
        $fourth = $this->plantVersion(DocumentState::Ready, $third);
        FakeErasureLedger::everyWriteTakes(self::HALF_THE_BUDGET);

        $interrupted = $this->eraseSeries($first);

        $this->assertSame([$fourth, $third], $interrupted->erased);
        $this->assertSame([$second, $first], $interrupted->remaining);
        $this->assertCount(2, FakeErasureLedger::attempts(), 'a version not started has no ledger entry');
        $this->assertSame('erased', $this->stateOfDocument($third), 'what was erased is durable');
        $this->assertSame('ready', $this->stateOfDocument($second), 'what was not started is whole');
        $this->assertNotNull($this->closedAtOf($first), 'the series stays closed between the calls');

        $repeat = $this->eraseSeries($first);

        $this->assertSame([$second, $first], $repeat->erased);
        $this->assertSame([], $repeat->remaining);
    }

    #[Test]
    public function everySeriesErasureStartsOneVersionHoweverLongTheClosingWaited(): void
    {
        $first = $this->plantVersion(DocumentState::Ready);
        $second = $this->plantVersion(DocumentState::Ready, $first);
        $useCase = $this->withClosingsThatTake(ErasureLimits::SERIES_START_BUDGET_SECONDS + 5);

        foreach ([[$second, [$first]], [$first, []]] as [$erased, $remaining]) {
            $erasure = $this->eraseSeries($first, $useCase);

            $this->assertSame([$erased], $erasure->erased);
            $this->assertSame($remaining, $erasure->remaining);
        }
    }

    #[Test]
    public function theTimeTheClosingWaitsIsSpentFromTheBudget(): void
    {
        $first = $this->plantVersion(DocumentState::Ready);
        $second = $this->plantVersion(DocumentState::Ready, $first);
        $third = $this->plantVersion(DocumentState::Ready, $second);
        $fourth = $this->plantVersion(DocumentState::Ready, $third);
        // Ten seconds of closing and eight of the first write spend it; without the closing, a second one would start.
        FakeErasureLedger::everyWriteTakes(self::HALF_THE_BUDGET);

        $erasure = $this->eraseSeries($first, $this->withClosingsThatTake(10));

        $this->assertSame([$fourth], $erasure->erased);
        $this->assertSame([$third, $second, $first], $erasure->remaining);
    }

    #[Test]
    public function aRunThatLeavesVersionsIsLoggedAsAWarningAndAFinishedOneIsNot(): void
    {
        $first = $this->plantVersion(DocumentState::Ready);
        $this->plantVersion(DocumentState::Ready, $first);
        $log = new TestHandler();
        $useCase = $this->withClosingsThatTake(ErasureLimits::SERIES_START_BUDGET_SECONDS, $log);

        $this->eraseSeries($first, $useCase);
        $this->assertTrue($log->hasWarningThatContains('A document series erasure ended with versions left to erase.'));
        $this->assertFalse($log->hasInfoThatContains('A document series was erased by an operator.'));
        $log->clear();

        $this->eraseSeries($first, $useCase);
        $this->assertTrue($log->hasInfoThatContains('A document series was erased by an operator.'));
        $this->assertFalse($log->hasWarningRecords());
    }

    #[Test]
    public function aRepeatWhoseFirstLedgerEntryFailsLeavesTheSeriesClosed(): void
    {
        $first = $this->plantVersion(DocumentState::Ready);
        $second = $this->plantVersion(DocumentState::Ready, $first);
        $this->plantVersion(DocumentState::Ready, $second);
        FakeErasureLedger::everyWriteTakes(self::HALF_THE_BUDGET);
        $this->eraseSeries($first);
        FakeErasureLedger::failWrites();

        try {
            $this->eraseSeries($first);
            $this->fail('A ledger that cannot be written stops the repeat.');
        } catch (SeriesErasureStopped $seriesErasureStopped) {
            $this->assertInstanceOf(ErasureLedgerUnavailable::class, $seriesErasureStopped->getPrevious());
        }

        $this->assertNotNull($this->closedAtOf($first), 'an earlier call erased a version of it');
        $this->assertSame('ready', $this->stateOfDocument($first));
    }

    /**
     * The real use case, over a closing that waits this long each time.
     */
    private function withClosingsThatTake(int $seconds, ?TestHandler $log = null): EraseDocument
    {
        return new EraseDocument(
            $this->service(DocumentRepository::class),
            $this->service(ErasureLedger::class),
            $this->service(ApplyErasure::class),
            new Logger('test', [$log ?? new TestHandler()]),
            $this->service(DocumentSeriesRepository::class),
            new SlowClosingVersionSlots($this->service(DocumentVersionSlots::class), $seconds),
            $this->service(Clock::class),
            $this->service(TenantContext::class),
        );
    }

    private function eraseSeries(string $seriesId, ?EraseDocument $useCase = null): SeriesErasure
    {
        return ($useCase ?? $this->service(EraseDocument::class))
            ->eraseSeries($seriesId, ErasureReason::RetentionExpired, Uuid::generate())
        ;
    }

    private function closedAtOf(string $seriesId): ?string
    {
        $closedAt = $this->connection()->fetchOne(
            'SELECT closed_at FROM document_series WHERE id = CAST(:id AS UUID)',
            ['id' => $seriesId],
        );

        return \is_string($closedAt) ? $closedAt : null;
    }
}
