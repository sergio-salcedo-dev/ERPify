<?php

declare(strict_types=1);

namespace Erpify\Shared\Event\Infrastructure\Messenger\Maintenance;

use Erpify\Shared\Event\Application\EventLogHold;
use Erpify\Shared\Event\Application\EventLogHoldReader;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * One `error` line on each tick while the hold lasts past the threshold, naming the database process an operator ends.
 */
#[AsMessageHandler]
final readonly class ReportEventLogHoldHandler
{
    public function __construct(
        private EventLogHoldReader $reader,
        #[Autowire(service: 'monolog.logger.observability')]
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(ReportEventLogHoldMessage $message): void
    {
        $hold = $this->reader->oldest();

        if (!$hold instanceof EventLogHold || $hold->openForSeconds <= $message->maxSeconds) {
            return;
        }

        $this->logger->error('The projections wait for a transaction that appended to the event log.', [
            'databaseProcess' => $hold->databaseProcess,
            'openForSeconds' => $hold->openForSeconds,
            'maxSeconds' => $message->maxSeconds,
        ]);
    }
}
