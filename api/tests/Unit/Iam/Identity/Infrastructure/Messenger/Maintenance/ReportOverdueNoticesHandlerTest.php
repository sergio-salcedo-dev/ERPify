<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Infrastructure\Messenger\Maintenance;

use DateInterval;
use DateTimeImmutable;
use Erpify\Iam\Identity\Domain\OverdueNotice;
use Erpify\Iam\Identity\Domain\OverdueNoticeSource;
use Erpify\Iam\Identity\Infrastructure\Messenger\Maintenance\ReportOverdueNoticesHandler;
use Erpify\Iam\Identity\Infrastructure\Messenger\Maintenance\ReportOverdueNoticesMessage;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Unit\Iam\Identity\Application\InMemoryOverdueNoticeDirectory;
use Erpify\Tests\Unit\Iam\Identity\Application\RecordingLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use RuntimeException;

/**
 * A notice that has reached nobody for a day is reported to an operator, whatever else was reported before it, and an
 * hourly tick over one that is never delivered does not report it every hour.
 *
 * @internal
 */
#[CoversClass(ReportOverdueNoticesHandler::class)]
#[CoversClass(OverdueNotice::class)]
final class ReportOverdueNoticesHandlerTest extends TestCase
{
    private const string OWED_AT = '2041-03-07T10:15:20+00:00';

    private InMemoryOverdueNoticeDirectory $notices;

    protected function setUp(): void
    {
        parent::setUp();
        $this->notices = new InMemoryOverdueNoticeDirectory();
    }

    #[Test]
    public function aNoticeNobodyReceivesIsReportedAfterADayAndThenEachTimeItsAgeDoubles(): void
    {
        $this->notices->owe(OverdueNoticeSource::AdministratorAlert, 'a', self::OWED_AT, 7);
        $logger = new RecordingLogger();

        for ($hour = 0; $hour <= 24 * 30; ++$hour) {
            $this->tick($logger, $hour);
        }

        $this->assertSame([24, 48, 96, 192, 384], $this->reported($logger, 'oldestAgeHours'));
        $first = $logger->records[0] ?? null;
        $this->assertNotNull($first);
        $this->assertSame(LogLevel::ERROR, $first['level']);
        $this->assertSame(['count' => 1, 'oldestAgeHours' => 24, 'attempts' => 7], $first['context']);
    }

    /** What an old one already reported must not do is hide the news that another cannot be delivered either. */
    #[Test]
    public function aNoticeNewlyOverdueIsReportedBesideAnOldOneAlreadyReported(): void
    {
        $this->notices->owe(OverdueNoticeSource::AdministratorAlert, 'old', self::OWED_AT);
        $logger = new RecordingLogger();
        $this->tick($logger, 24 * 10);
        $this->assertSame([240], $this->reported($logger, 'oldestAgeHours'));

        $this->notices->owe(OverdueNoticeSource::SignInLockout, 'new', '2041-03-17T10:15:20+00:00');
        $this->tick($logger, 24 * 11 - 1);
        $this->tick($logger, 24 * 11);
        $this->tick($logger, 24 * 11 + 1);

        $this->assertSame([240, 24], $this->reported($logger, 'oldestAgeHours'));
        $this->assertSame([1, 1], $this->reported($logger, 'count'));
    }

    #[Test]
    public function aBacklogIsOneLineThatMarksAllOfIt(): void
    {
        $this->notices->owe(OverdueNoticeSource::SecondStep, 'b', '2041-03-07T14:15:20+00:00', 2);
        $this->notices->owe(OverdueNoticeSource::AdministratorAlert, 'a', self::OWED_AT, 9);
        $this->notices->owe(OverdueNoticeSource::SignInLockout, 'c', '2041-03-07T12:15:20+00:00', 3);
        $logger = new RecordingLogger();

        $this->tick($logger, 30);
        $this->tick($logger, 31);

        $this->assertSame(
            [['count' => 3, 'oldestAgeHours' => 30, 'attempts' => 9]],
            \array_column($logger->records, 'context'),
        );
    }

    /** A clock set back leaves a report dated in the future, which would silence the notice for ever. */
    #[Test]
    public function aReportDatedInTheFutureCountsAsNone(): void
    {
        $this->notices->owe(OverdueNoticeSource::AdministratorAlert, 'a', self::OWED_AT);
        $logger = new RecordingLogger();

        $this->tick($logger, 24 * 365);
        $this->tick($logger, 25);
        $this->tick($logger, 26);

        $this->assertSame([24 * 365, 25], $this->reported($logger, 'oldestAgeHours'));
    }

    #[Test]
    public function nothingOwedIsNothingToReport(): void
    {
        $logger = new RecordingLogger();

        $this->tick($logger, 48);

        $this->assertSame([], $logger->records);
    }

    /** A line that could not be written has told nobody, so the next tick has to try it again. */
    #[Test]
    public function aLineThatCouldNotBeWrittenIsTriedAgain(): void
    {
        $this->notices->owe(OverdueNoticeSource::AdministratorAlert, 'a', self::OWED_AT);

        $brokenSink = $this->createStub(LoggerInterface::class);
        $brokenSink->method('error')->willThrowException(new RuntimeException('the sink is full'));

        try {
            $this->tick($brokenSink, 24);
            $this->fail('the fault of the sink was hidden');
        } catch (RuntimeException $runtimeException) {
            $this->assertSame('the sink is full', $runtimeException->getMessage());
        }

        $logger = new RecordingLogger();
        $this->tick($logger, 25);

        $this->assertCount(1, $logger->records);
    }

    /**
     * @return list<mixed>
     */
    private function reported(RecordingLogger $logger, string $key): array
    {
        return \array_column(\array_column($logger->records, 'context'), $key);
    }

    private function tick(LoggerInterface $logger, int $hoursAfter): void
    {
        $clock = new FixedClock((new DateTimeImmutable(self::OWED_AT))->add(new DateInterval("PT{$hoursAfter}H")));
        SystemClock::set($clock);

        (new ReportOverdueNoticesHandler($this->notices, $clock, $logger))(new ReportOverdueNoticesMessage());
    }
}
