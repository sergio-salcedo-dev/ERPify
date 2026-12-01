<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Closure;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Throwable;

/**
 * Best-effort wrapper around {@see SecondStepNoticeEmailSender}: it swallows (and reports for ops) any mailer
 * failure and answers whether the notice left, so the tick stamps a notice only behind a send that succeeded and a
 * mailer outage never buys silence about a live lock, and an act that mails after its commit cannot turn its success
 * into an error. Mirrors {@see SendAccountLockedEmailBestEffort}; the report goes to the always-on `observability`
 * channel, bound in `services.yaml`, and never carries the address.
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
        return $this->attempt(
            function () use ($recipientEmail): void {
                $this->sender->sendLockNotice($recipientEmail);
            },
            'Second step locked; lock notification skipped (send failed).',
        );
    }

    public function sendLiftedLockNotice(#[SensitiveParameter] string $recipientEmail): bool
    {
        return $this->attempt(
            function () use ($recipientEmail): void {
                $this->sender->sendLiftedLockNotice($recipientEmail);
            },
            'Second step locked and lifted; lock notification skipped (send failed).',
        );
    }

    public function sendAdministratorAlert(#[SensitiveParameter] string $recipientEmail): bool
    {
        return $this->attempt(
            function () use ($recipientEmail): void {
                $this->sender->sendAdministratorAlert($recipientEmail);
            },
            'Administrator second step locked; administrator alert skipped (send failed).',
        );
    }

    public function sendClearedFailuresNotice(#[SensitiveParameter] string $recipientEmail): bool
    {
        return $this->attempt(
            function () use ($recipientEmail): void {
                $this->sender->sendClearedFailuresNotice($recipientEmail);
            },
            'Wrong codes cleared by an accepted one; notification skipped (send failed).',
        );
    }

    public function sendRecoveryCodeUsedNotice(#[SensitiveParameter] string $recipientEmail, int $uses): bool
    {
        return $this->attempt(
            function () use ($recipientEmail, $uses): void {
                $this->sender->sendRecoveryCodeUsedNotice($recipientEmail, $uses);
            },
            'Recovery code used; notification skipped (send failed).',
        );
    }

    public function sendRecoveryCodesReplacedNotice(#[SensitiveParameter] string $recipientEmail): bool
    {
        return $this->attempt(
            function () use ($recipientEmail): void {
                $this->sender->sendRecoveryCodesReplacedNotice($recipientEmail);
            },
            'Recovery codes replaced; notification skipped (send failed).',
        );
    }

    public function sendFactorDisabledNotice(
        #[SensitiveParameter]
        string $recipientEmail,
        UntoldSecondStepFacts $untold,
    ): bool {
        return $this->attempt(
            function () use ($recipientEmail, $untold): void {
                $this->sender->sendFactorDisabledNotice($recipientEmail, $untold);
            },
            'Second factor disabled; notification skipped (send failed).',
        );
    }

    public function sendFactorResetNotice(
        #[SensitiveParameter]
        string $recipientEmail,
        UntoldSecondStepFacts $untold,
    ): bool {
        return $this->attempt(
            function () use ($recipientEmail, $untold): void {
                $this->sender->sendFactorResetNotice($recipientEmail, $untold);
            },
            'Second factor reset; notification skipped (send failed).',
        );
    }

    public function sendFactorResetAdministratorAlert(#[SensitiveParameter] string $recipientEmail): bool
    {
        return $this->attempt(
            function () use ($recipientEmail): void {
                $this->sender->sendFactorResetAdministratorAlert($recipientEmail);
            },
            'Administrator second factor reset; administrator alert skipped (send failed).',
        );
    }

    /**
     * @param Closure(): void $send
     */
    private function attempt(Closure $send, string $skipped): bool
    {
        try {
            $send();

            return true;
        } catch (Throwable $throwable) {
            $this->logger->warning($skipped, ['exception' => $throwable]);

            return false;
        }
    }
}
