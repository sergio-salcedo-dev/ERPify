<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Messenger\Maintenance;

use Erpify\Iam\Identity\Domain\Entity\OwedAdministratorAlert;
use Erpify\Iam\Identity\Domain\Repository\OwedAdministratorAlertRepository;
use Erpify\Shared\Clock\Domain\Clock;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Tells an operator that an alert owed to administrators has reached none of them for a day or more, with one `error`
 * line on `observability`, the channel of the dead-letter alarm. A mail server that refuses a delivery raises nothing
 * by itself: the row is put off and tried again for ever.
 *
 * Only the oldest alert is read, so a backlog is one line and not one for each alert. That row remembers when it was
 * reported, and is reported again only once it is twice as old ({@see OwedAdministratorAlert::isOverdueToReportAt()}).
 * The mark is saved after the line, so a line that could not be written is tried again on the next tick. It carries the
 * alert's age and attempts, and nothing about the person it is about.
 */
#[AsMessageHandler]
final readonly class ReportOverdueAdministratorAlertsHandler
{
    private const int SECONDS_PER_HOUR = 3600;

    public function __construct(
        private OwedAdministratorAlertRepository $alerts,
        private Clock $clock,
        #[Autowire(service: 'monolog.logger.observability')]
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(ReportOverdueAdministratorAlertsMessage $message): void
    {
        unset($message);

        $now = $this->clock->now();
        $oldest = $this->alerts->oldest();

        if (!$oldest instanceof OwedAdministratorAlert || !$oldest->isOverdueToReportAt($now)) {
            return;
        }

        $this->logger->error('An alert owed to administrators has reached none of them.', [
            'oldestAgeHours' => \intdiv($oldest->secondsOwedAt($now), self::SECONDS_PER_HOUR),
            'attempts' => $oldest->attempts(),
        ]);

        $oldest->markOverdueReported($now);
        $this->alerts->save($oldest);
    }
}
