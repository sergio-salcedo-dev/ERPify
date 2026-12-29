<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Event\Infrastructure\Messenger\Maintenance;

use Erpify\Shared\Event\Application\EventLogHold;
use Erpify\Shared\Event\Application\EventLogHoldReader;
use Erpify\Shared\Event\Infrastructure\Messenger\Maintenance\ReportEventLogHoldHandler;
use Erpify\Shared\Event\Infrastructure\Messenger\Maintenance\ReportEventLogHoldMessage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * @internal
 */
#[CoversClass(ReportEventLogHoldHandler::class)]
#[CoversClass(ReportEventLogHoldMessage::class)]
#[CoversClass(EventLogHold::class)]
final class ReportEventLogHoldHandlerTest extends TestCase
{
    #[Test]
    public function itNamesTheProcessThatHoldsTheProjectionsPastTheThreshold(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with(
            'The projections wait for a transaction that appended to the event log.',
            ['databaseProcess' => 42, 'openForSeconds' => 301, 'maxSeconds' => 300],
        );

        $this->report(new EventLogHold(42, 301), $logger);
    }

    #[DataProvider('provideItIsSilentOtherwiseCases')]
    #[Test]
    public function itIsSilentOtherwise(?EventLogHold $hold): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('error');

        $this->report($hold, $logger);
    }

    /**
     * @return iterable<string, array{?EventLogHold}>
     */
    public static function provideItIsSilentOtherwiseCases(): iterable
    {
        yield 'nobody is appending' => [null];
        yield 'an append in course' => [new EventLogHold(42, 300)];
    }

    private function report(?EventLogHold $hold, LoggerInterface $logger): void
    {
        $reader = $this->createStub(EventLogHoldReader::class);
        $reader->method('oldest')->willReturn($hold);

        (new ReportEventLogHoldHandler($reader, $logger))(new ReportEventLogHoldMessage());
    }
}
