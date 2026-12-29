<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Infrastructure\Messenger\Maintenance;

use DateInterval;
use DateTimeImmutable;
use Erpify\Iam\Identity\Domain\Entity\OwedAdministratorAlert;
use Erpify\Iam\Identity\Domain\Enum\AdministratorAlertKind;
use Erpify\Iam\Identity\Infrastructure\Messenger\Maintenance\ReportOverdueAdministratorAlertsHandler;
use Erpify\Iam\Identity\Infrastructure\Messenger\Maintenance\ReportOverdueAdministratorAlertsMessage;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Unit\Iam\Identity\Application\InMemoryOwedAdministratorAlertRepository;
use Erpify\Tests\Unit\Iam\Identity\Application\RecordingLogger;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use RuntimeException;

/**
 * An alert owed for a day is reported to an operator, and an hourly tick over one that is never delivered does not
 * report it every hour.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the row, its doubles, the two clocks and the tick
 */
#[CoversClass(ReportOverdueAdministratorAlertsHandler::class)]
#[CoversClass(OwedAdministratorAlert::class)]
final class ReportOverdueAdministratorAlertsHandlerTest extends TestCase
{
    private const string OWED_AT = '2041-03-07T10:15:20+00:00';

    private InMemoryOwedAdministratorAlertRepository $alerts;

    protected function setUp(): void
    {
        parent::setUp();
        $this->alerts = new InMemoryOwedAdministratorAlertRepository();
    }

    #[Test]
    public function anAlertNobodyReceivesIsReportedAfterADayAndThenEachTimeItsAgeDoubles(): void
    {
        $this->oweAt(self::OWED_AT)->recordFailedDelivery(new DateTimeImmutable(self::OWED_AT));
        $logger = new RecordingLogger();

        for ($hour = 0; $hour <= 24 * 30; ++$hour) {
            $this->tick($logger, $hour);
        }

        $this->assertSame([24, 48, 96, 192, 384], $this->agesReported($logger));
        $first = $logger->records[0] ?? null;
        $this->assertNotNull($first);
        $this->assertSame(LogLevel::ERROR, $first['level']);
        $this->assertSame(['oldestAgeHours' => 24, 'attempts' => 1], $first['context']);
    }

    #[Test]
    public function aBacklogIsOneLineAboutItsOldestAlert(): void
    {
        $this->oweAt('2041-03-07T14:15:20+00:00');
        $this->oweAt(self::OWED_AT);
        $this->oweAt('2041-03-07T12:15:20+00:00');
        $logger = new RecordingLogger();

        $this->tick($logger, 30);
        $this->tick($logger, 31);

        $this->assertSame([30], $this->agesReported($logger));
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
        $this->oweAt(self::OWED_AT);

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
    private function agesReported(RecordingLogger $logger): array
    {
        return \array_column(\array_column($logger->records, 'context'), 'oldestAgeHours');
    }

    private function tick(LoggerInterface $logger, int $hoursAfter): void
    {
        $clock = new FixedClock((new DateTimeImmutable(self::OWED_AT))->add(new DateInterval("PT{$hoursAfter}H")));
        SystemClock::set($clock);

        (new ReportOverdueAdministratorAlertsHandler($this->alerts, $clock, $logger))(
            new ReportOverdueAdministratorAlertsMessage(),
        );
    }

    private function oweAt(string $instant): OwedAdministratorAlert
    {
        SystemClock::set(FixedClock::at($instant));
        $alert = OwedAdministratorAlert::owe(AdministratorAlertKind::FactorReset, UserMother::DEFAULT_ID);
        $this->alerts->owe($alert);

        return $alert;
    }
}
