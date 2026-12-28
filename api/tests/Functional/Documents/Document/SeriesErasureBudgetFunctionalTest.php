<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Documents\Document;

use Erpify\Documents\Document\Application\Erasure\EraseDocument;
use Erpify\Documents\Document\Application\Erasure\SeriesErasure;
use Erpify\Documents\Document\Domain\DocumentState;
use Erpify\Documents\Document\Domain\Erasure\ErasureLimits;
use Erpify\Documents\Document\Domain\Erasure\ErasureReason;
use Erpify\Documents\Document\Domain\Exception\ErasureLedgerUnavailable;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Erasure\FakeErasureLedger;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The time a series erasure may go on starting versions, against real Postgres and a ledger whose writes take time on
 * the application's clock: what a run that spends it leaves behind, and that repeating it always ends.
 *
 * @internal
 */
#[CoversClass(EraseDocument::class)]
#[CoversClass(SeriesErasure::class)]
final class SeriesErasureBudgetFunctionalTest extends KernelTestCase
{
    use PlantsVersionSeries;
    use ResolvesContainerServices;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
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
        // One write leaves the budget unspent and two spend it.
        FakeErasureLedger::everyWriteTakes(\intdiv(ErasureLimits::SERIES_START_BUDGET_SECONDS + 1, 2));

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
    public function everySeriesErasureStartsOneVersionHoweverLongTheFirstOneTakes(): void
    {
        $first = $this->plantVersion(DocumentState::Ready);
        $second = $this->plantVersion(DocumentState::Ready, $first);
        FakeErasureLedger::everyWriteTakes(ErasureLimits::SERIES_START_BUDGET_SECONDS * 10);

        foreach ([[$second, [$first]], [$first, []]] as [$erased, $remaining]) {
            $erasure = $this->eraseSeries($first);

            $this->assertSame([$erased], $erasure->erased);
            $this->assertSame($remaining, $erasure->remaining);
        }
    }

    #[Test]
    public function aRepeatWhoseFirstLedgerEntryFailsLeavesTheSeriesClosed(): void
    {
        $first = $this->plantVersion(DocumentState::Ready);
        $this->plantVersion(DocumentState::Ready, $first);
        FakeErasureLedger::everyWriteTakes(ErasureLimits::SERIES_START_BUDGET_SECONDS);
        $this->eraseSeries($first);
        FakeErasureLedger::failWrites();

        try {
            $this->eraseSeries($first);
            $this->fail('A ledger that cannot be written stops the repeat.');
        } catch (ErasureLedgerUnavailable) {
            $this->addToAssertionCount(1);
        }

        $this->assertNotNull($this->closedAtOf($first), 'an earlier call erased a version of it');
        $this->assertSame('ready', $this->stateOfDocument($first));
    }

    private function eraseSeries(string $seriesId): SeriesErasure
    {
        return $this->service(EraseDocument::class)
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
