<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Messenger\Maintenance;

use DateInterval;
use Erpify\Iam\Identity\Domain\OverdueNotice;
use Erpify\Iam\Identity\Domain\Repository\OverdueNoticeDirectory;
use Erpify\Shared\Clock\Domain\Clock;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Tells an operator that security notices have reached nobody for a day or more, with one `error` line on
 * `observability`, the channel of the dead-letter alarm. A mail server that refuses a delivery raises nothing by
 * itself: the notice is put off and tried again for ever.
 *
 * A tick writes one line for everything that has to be reported, however much it is, and none when nothing does
 * ({@see OverdueNotice::isToReportAt()}). Each notice remembers when it was reported, so an old one already reported
 * never hides one that becomes overdue after it. The marks are saved after the line, so a line that could not be
 * written is tried again on the next tick. It carries how many there are, and the age and attempts of the oldest, and
 * nothing about the people they are about.
 */
#[AsMessageHandler]
final readonly class ReportOverdueNoticesHandler
{
    private const int SECONDS_PER_HOUR = 3600;

    public function __construct(
        private OverdueNoticeDirectory $notices,
        private Clock $clock,
        #[Autowire(service: 'monolog.logger.observability')]
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(ReportOverdueNoticesMessage $message): void
    {
        unset($message);

        $now = $this->clock->now();
        $since = $now->sub(new DateInterval('PT' . OverdueNotice::OVERDUE_AFTER_SECONDS . 'S'));
        $toReport = \array_values(\array_filter(
            $this->notices->reachingNobodySince($since),
            static fn (OverdueNotice $notice): bool => $notice->isToReportAt($now),
        ));

        if ([] === $toReport) {
            return;
        }

        $this->logger->error('Security notices have reached nobody for a day or more.', [
            'count' => \count($toReport),
            'oldestAgeHours' => \intdiv($toReport[0]->ageAt($now), self::SECONDS_PER_HOUR),
            'attempts' => $toReport[0]->attempts,
        ]);

        $this->notices->markReported($toReport, $now);
    }
}
