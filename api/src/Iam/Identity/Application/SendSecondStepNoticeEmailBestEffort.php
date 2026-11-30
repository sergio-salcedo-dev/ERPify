<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Throwable;

/**
 * Best-effort wrapper around {@see SecondStepNoticeEmailSender}: it swallows (and reports for ops) any mailer
 * failure and answers whether the notice left, so the tick stamps a notice only behind a send that succeeded and a
 * mailer outage never buys silence about a live lock. Mirrors {@see SendAccountLockedEmailBestEffort}; the report
 * goes to the always-on `observability` channel, bound in `services.yaml`.
 */
final readonly class SendSecondStepNoticeEmailBestEffort
{
    public function __construct(
        private SecondStepNoticeEmailSender $sender,
        private LoggerInterface $logger,
    ) {
    }

    public function sendLockNotice(#[SensitiveParameter] string $recipientEmail): bool
    {
        try {
            $this->sender->sendLockNotice($recipientEmail);

            return true;
        } catch (Throwable $throwable) {
            $this->logger->warning(
                'Second step locked; lock notification skipped (send failed).',
                ['exception' => $throwable],
            );

            return false;
        }
    }

    public function sendAdministratorAlert(#[SensitiveParameter] string $recipientEmail): bool
    {
        try {
            $this->sender->sendAdministratorAlert($recipientEmail);

            return true;
        } catch (Throwable $throwable) {
            $this->logger->warning(
                'Administrator second step locked; administrator alert skipped (send failed).',
                ['exception' => $throwable],
            );

            return false;
        }
    }

    public function sendClearedFailuresNotice(#[SensitiveParameter] string $recipientEmail): bool
    {
        try {
            $this->sender->sendClearedFailuresNotice($recipientEmail);

            return true;
        } catch (Throwable $throwable) {
            $this->logger->warning(
                'Wrong codes cleared by an accepted one; notification skipped (send failed).',
                ['exception' => $throwable],
            );

            return false;
        }
    }

    public function sendRecoveryCodeUsedNotice(#[SensitiveParameter] string $recipientEmail): bool
    {
        try {
            $this->sender->sendRecoveryCodeUsedNotice($recipientEmail);

            return true;
        } catch (Throwable $throwable) {
            $this->logger->warning(
                'Recovery code used; notification skipped (send failed).',
                ['exception' => $throwable],
            );

            return false;
        }
    }
}
