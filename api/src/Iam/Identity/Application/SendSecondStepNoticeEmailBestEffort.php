<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Closure;
use Erpify\Iam\Identity\Domain\MailRecipient;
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

    public function sendLockNotice(#[SensitiveParameter] MailRecipient $recipient): bool
    {
        return $this->attempt(
            function () use ($recipient): void {
                $this->sender->sendLockNotice($recipient);
            },
            'Second step locked; lock notification skipped (send failed).',
        );
    }

    public function sendLiftedLockNotice(#[SensitiveParameter] MailRecipient $recipient): bool
    {
        return $this->attempt(
            function () use ($recipient): void {
                $this->sender->sendLiftedLockNotice($recipient);
            },
            'Second step locked and lifted; lock notification skipped (send failed).',
        );
    }

    public function sendAdministratorAlert(#[SensitiveParameter] MailRecipient $recipient): bool
    {
        return $this->attempt(
            function () use ($recipient): void {
                $this->sender->sendAdministratorAlert($recipient);
            },
            'Administrator second step locked; administrator alert skipped (send failed).',
        );
    }

    public function sendClearedFailuresNotice(#[SensitiveParameter] MailRecipient $recipient): bool
    {
        return $this->attempt(
            function () use ($recipient): void {
                $this->sender->sendClearedFailuresNotice($recipient);
            },
            'Wrong codes cleared by an accepted one; notification skipped (send failed).',
        );
    }

    public function sendRecoveryCodeUsedNotice(#[SensitiveParameter] MailRecipient $recipient, int $uses): bool
    {
        return $this->attempt(
            function () use ($recipient, $uses): void {
                $this->sender->sendRecoveryCodeUsedNotice($recipient, $uses);
            },
            'Recovery code used; notification skipped (send failed).',
        );
    }

    public function sendRecoveryCodesReplacedNotice(#[SensitiveParameter] MailRecipient $recipient): bool
    {
        return $this->attempt(
            function () use ($recipient): void {
                $this->sender->sendRecoveryCodesReplacedNotice($recipient);
            },
            'Recovery codes replaced; notification skipped (send failed).',
        );
    }

    public function sendFactorDisabledNotice(
        #[SensitiveParameter]
        MailRecipient $recipient,
        UntoldSecondStepFacts $untold,
    ): bool {
        return $this->attempt(
            function () use ($recipient, $untold): void {
                $this->sender->sendFactorDisabledNotice($recipient, $untold);
            },
            'Second factor disabled; notification skipped (send failed).',
        );
    }

    public function sendFactorResetNotice(
        #[SensitiveParameter]
        MailRecipient $recipient,
        UntoldSecondStepFacts $untold,
    ): bool {
        return $this->attempt(
            function () use ($recipient, $untold): void {
                $this->sender->sendFactorResetNotice($recipient, $untold);
            },
            'Second factor reset; notification skipped (send failed).',
        );
    }

    public function sendFactorResetAdministratorAlert(#[SensitiveParameter] MailRecipient $recipient): bool
    {
        return $this->attempt(
            function () use ($recipient): void {
                $this->sender->sendFactorResetAdministratorAlert($recipient);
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
