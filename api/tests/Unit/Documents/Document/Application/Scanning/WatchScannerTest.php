<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Documents\Document\Application\Scanning;

use DateTimeImmutable;
use Erpify\Documents\Document\Application\Scanning\WatchScanner;
use Erpify\Documents\Document\Domain\Scanning\ScannerCondition;
use Erpify\Documents\Document\Domain\Scanning\StandingCondition;
use Erpify\Documents\Document\Domain\ScanPolicy;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Double\Scanner\FakeMalwareScanner;
use Erpify\Tests\Functional\Shared\Persistence\Fixtures\RecordingLogger;
use Erpify\Tests\Support\PHPUnit\FreezeSystemClockExtension;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What a run of one-minute passes says about the scanner itself: once when a condition has stood long enough, again at
 * its own interval, and once when it ends.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") one test per thing a run of passes can find
 */
#[CoversClass(WatchScanner::class)]
#[CoversClass(StandingCondition::class)]
final class WatchScannerTest extends TestCase
{
    private const string DOWN = 'The malware scanner does not answer and documents wait for it.';

    private const string BACK = 'The malware scanner answers again.';

    private const string STALE = 'The malware signatures are stale or of an unknown age; scans still count.';

    private const string FRESH = 'The malware signatures are fresh again.';

    private const int MINUTE = 60;

    private RecordingLogger $logger;

    private InMemoryStandingConditions $conditions;

    private CountedScanBacklog $backlog;

    private DateTimeImmutable $now;

    #[Override]
    protected function setUp(): void
    {
        FakeMalwareScanner::reset();
        $this->logger = new RecordingLogger();
        $this->conditions = new InMemoryStandingConditions();
        $this->backlog = new CountedScanBacklog(waiting: 3);
        $this->now = SystemClock::now();
        FakeMalwareScanner::publishSignatures($this->now);
    }

    protected function tearDown(): void
    {
        FakeMalwareScanner::reset();
        FreezeSystemClockExtension::pin();
        parent::tearDown();
    }

    #[Test]
    public function anOutageIsReportedAfterFiveMinutesOfSilentPassesWithHowManyDocumentsWait(): void
    {
        $since = $this->now;

        $this->silentPasses(5);
        $this->assertSame([], $this->messages(), 'a restart that takes four minutes is not an outage');

        $this->silentPasses(1);

        $this->assertSame([self::DOWN], $this->messages());
        $this->assertSame('error', $this->record(0)['level']);
        $this->assertSame(
            ['since' => $since->format(DATE_ATOM), 'waiting' => 3],
            $this->record(0)['context'],
        );
    }

    #[Test]
    public function aLongOutageIsReportedOnceAnHourAndNotOncePerPass(): void
    {
        $this->silentPasses(6);
        $this->silentPasses(59);
        $this->assertCount(1, $this->messages());

        $this->silentPasses(1);

        $this->assertSame([self::DOWN, self::DOWN], $this->messages());
    }

    #[Test]
    public function anOutageNobodyWaitsForIsReportedWhenADocumentArrives(): void
    {
        $this->backlog->waiting = 0;
        $this->silentPasses(30);
        $this->assertSame([], $this->messages());

        $this->backlog->waiting = 1;
        $this->silentPasses(1);

        $this->assertSame([self::DOWN], $this->messages());
    }

    #[Test]
    public function theReturnOfAReportedOutageIsSaidOnce(): void
    {
        $since = $this->now;
        $this->silentPasses(6);
        $this->answeredPasses(3);

        $this->assertSame([self::DOWN, self::BACK], $this->messages());
        $this->assertSame('notice', $this->record(1)['level']);
        $this->assertSame(['since' => $since->format(DATE_ATOM)], $this->record(1)['context']);
    }

    #[Test]
    public function aFailedProbeBetweenTwoThatAnsweredSaysNothingAndDoesNotAddUp(): void
    {
        for ($minute = 0; $minute < 10; ++$minute) {
            $this->silentPasses(1);
            $this->answeredPasses(1);
        }

        $this->assertSame([], $this->messages());
    }

    #[Test]
    public function signaturesOlderThanTheStatedAgeAreReportedOnceADayUntilTheyAreRefreshed(): void
    {
        $published = $this->now->modify('-' . ScanPolicy::SIGNATURES_MAX_AGE_SECONDS . ' seconds');
        FakeMalwareScanner::publishSignatures($published);

        $this->answeredPasses(1);
        $this->assertSame([], $this->messages(), 'the stated age itself is not past it');

        $this->answeredPasses(6);
        $this->assertSame([self::STALE], $this->messages());
        $this->assertSame('error', $this->record(0)['level']);
        $this->assertSame(
            ['publishedAt' => $published->format(DATE_ATOM), 'maxAgeSeconds' => ScanPolicy::SIGNATURES_MAX_AGE_SECONDS],
            $this->record(0)['context'],
        );

        $this->answeredPasses(24 * 60 - 1);
        $this->assertCount(1, $this->messages());
        $this->answeredPasses(1);
        $this->assertCount(2, $this->messages());

        FakeMalwareScanner::publishSignatures($this->now);
        $this->answeredPasses(2);
        $this->assertSame([self::STALE, self::STALE, self::FRESH], $this->messages());
    }

    #[Test]
    public function signaturesWhoseAgeTheScannerDoesNotTellAreReportedToo(): void
    {
        FakeMalwareScanner::publishSignatures(null);

        $this->answeredPasses(5);
        $this->assertSame([], $this->messages(), 'one answer lost is not a condition');
        $this->answeredPasses(1);

        $this->assertSame([self::STALE], $this->messages());
        $this->assertNull($this->record(0)['context']['publishedAt'] ?? null);
    }

    #[Test]
    public function anOutageBeforeAStopDoesNotCountTheStop(): void
    {
        $this->silentPasses(2);
        $this->now = $this->now->modify('+2 hours');

        $this->silentPasses(5);
        $this->assertSame([], $this->messages(), 'nobody watched the scanner while the workers were stopped');

        $this->silentPasses(1);
        $this->assertSame([self::DOWN], $this->messages());
    }

    #[Test]
    public function aReportedOutageAStopInterruptedIsStillSaidToEnd(): void
    {
        $this->silentPasses(6);
        $this->now = $this->now->modify('+2 hours');

        $this->answeredPasses(2);

        $this->assertSame([self::DOWN, self::BACK], $this->messages());
    }

    #[Test]
    public function anOutageAcrossAQuickRestartIsReportedOnTime(): void
    {
        $this->silentPasses(2);
        $this->now = $this->now->modify('+2 minutes');
        $this->silentPasses(1);
        $this->assertSame([], $this->messages());

        $this->silentPasses(1);

        $this->assertSame([self::DOWN], $this->messages());
    }

    #[Test]
    public function twoIsolatedAnswersWithoutAnAgeAreNoCondition(): void
    {
        FakeMalwareScanner::publishSignatures(null);

        $this->answeredPasses(1);
        $this->now = $this->now->modify('+10 minutes');
        $this->answeredPasses(1);

        $this->assertSame([], $this->messages());
    }

    #[Test]
    #[DataProvider('provideAnInstantStillToComeBeginsTheConditionNowCases')]
    public function anInstantStillToComeBeginsTheConditionNow(string $since, string $seenAt, ?string $reportedAt): void
    {
        $this->conditions->keep(ScannerCondition::Silent, StandingCondition::restore(
            $this->now->modify($since),
            $this->now->modify($seenAt),
            null === $reportedAt ? null : $this->now->modify($reportedAt),
        ));

        $this->silentPasses(5);
        $this->assertSame([], $this->messages());
        $this->silentPasses(1);

        $this->assertSame([self::DOWN], $this->messages());
    }

    /** @return iterable<string, array{string, string, string|null}> */
    public static function provideAnInstantStillToComeBeginsTheConditionNowCases(): iterable
    {
        yield 'its beginning' => ['+1 day', '-1 minute', null];

        yield 'the last pass that saw it' => ['-1 hour', '+1 day', null];

        yield 'its last report' => ['-1 hour', '-1 minute', '+1 day'];
    }

    #[Test]
    public function signaturesDatedFurtherAheadThanADayAreOfAnUnknownAge(): void
    {
        $ahead = ScanPolicy::SIGNATURES_MAX_AHEAD_SECONDS;
        FakeMalwareScanner::publishSignatures($this->now->modify('+' . $ahead . ' seconds'));
        $this->answeredPasses(10);
        $this->assertSame([], $this->messages());

        FakeMalwareScanner::publishSignatures($this->now->modify('+' . (2 * $ahead) . ' seconds'));
        $this->answeredPasses(6);

        $this->assertSame([self::STALE], $this->messages());
    }

    private function silentPasses(int $count): void
    {
        for ($pass = 0; $pass < $count; ++$pass) {
            $this->watch()->silent();
            $this->now = $this->now->modify('+' . self::MINUTE . ' seconds');
        }
    }

    private function answeredPasses(int $count): void
    {
        for ($pass = 0; $pass < $count; ++$pass) {
            $this->watch()->answered();
            $this->now = $this->now->modify('+' . self::MINUTE . ' seconds');
        }
    }

    /** Built for each pass: nothing but the stored conditions is carried from one to the next. */
    private function watch(): WatchScanner
    {
        $clock = new FixedClock($this->now);
        SystemClock::set($clock);

        return new WatchScanner(new FakeMalwareScanner(), $this->backlog, $this->conditions, $clock, $this->logger);
    }

    /**
     * @return list<string>
     */
    private function messages(): array
    {
        return \array_column($this->logger->records, 'message');
    }

    /**
     * @return array{level: mixed, message: string, context: array<mixed>}
     */
    private function record(int $index): array
    {
        $this->assertArrayHasKey($index, $this->logger->records);

        return $this->logger->records[$index];
    }
}
