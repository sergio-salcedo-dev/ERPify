<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Mail;

use Erpify\Iam\Identity\Application\SecondStepNoticeEmailSender;
use Erpify\Shared\Mailer\Infrastructure\BulletproofEmailChrome;
use Erpify\Shared\Mailer\Infrastructure\DeliverableSecurityTransport;
use Erpify\Shared\Mailer\Infrastructure\RedactingMailer;
use Erpify\Shared\Mailer\Infrastructure\SecuritySenderAddress;
use Override;
use SensitiveParameter;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * {@see SecondStepNoticeEmailSender} rendered through the shared {@see BulletproofEmailChrome}, the shape of
 * {@see SymfonySecondFactorEnabledEmailSender}: no link, no CTA, no token, and nothing that could act on the account
 * from the mail itself.
 *
 * The bodies are static and PII-free by design — no IP, time, device, count or name, the administrator alert
 * included, which does not say whose account locked: the audit trail does, for an administrator who signs in to
 * look. Each states one certain fact and points at the monitored security mailbox.
 */
#[AsAlias(SecondStepNoticeEmailSender::class)]
final readonly class SymfonySecondStepNoticeEmailSender implements SecondStepNoticeEmailSender
{
    private const string LOCK_SUBJECT = 'Two-step verification is locked on your ERPify account';

    private const string ALERT_SUBJECT = 'Two-step verification locked on an ERPify administrator account';

    private const string CLEARED_SUBJECT = 'Wrong verification codes were entered on your ERPify account';

    private const string RECOVERY_SUBJECT = 'A recovery code was used on your ERPify account';

    public function __construct(
        private RedactingMailer $mailer,
        private SecuritySenderAddress $securityFrom,
        private BulletproofEmailChrome $chrome,
        private DeliverableSecurityTransport $transport,
    ) {
    }

    #[Override]
    public function sendLockNotice(#[SensitiveParameter] string $recipientEmail): void
    {
        $this->deliver(
            $recipientEmail,
            self::LOCK_SUBJECT,
            'Two-step verification on your ERPify account is locked after repeated wrong verification codes.',
            // Not "change it" first: every password change re-proves the code too, which a locked step refuses.
            'Whoever entered them knew your password. Contact %s to unlock the second step, then change your password.',
        );
    }

    #[Override]
    public function sendAdministratorAlert(#[SensitiveParameter] string $recipientEmail): void
    {
        $this->deliver(
            $recipientEmail,
            self::ALERT_SUBJECT,
            'Two-step verification on an ERPify administrator account is locked after repeated wrong codes.',
            "Whoever entered them knew that administrator's password. Review the audit trail, or contact %s.",
        );
    }

    #[Override]
    public function sendClearedFailuresNotice(#[SensitiveParameter] string $recipientEmail): void
    {
        $this->deliver(
            $recipientEmail,
            self::CLEARED_SUBJECT,
            'Several wrong verification codes were entered on your ERPify account before a correct one.',
            'If those were not your own attempts, someone knows your password. Change it, and contact %s.',
        );
    }

    #[Override]
    public function sendRecoveryCodeUsedNotice(#[SensitiveParameter] string $recipientEmail): void
    {
        $this->deliver(
            $recipientEmail,
            self::RECOVERY_SUBJECT,
            'One of the recovery codes of your ERPify two-step verification was used, and it no longer works.',
            'If that was not you, someone holds your password and a recovery code. Contact %s.',
        );
    }

    private function deliver(
        #[SensitiveParameter]
        string $recipientEmail,
        string $subject,
        string $fact,
        string $remedy,
    ): void {
        $this->transport->ensureDeliverable();

        $from = $this->securityFrom->toString();

        $this->mailer->send(
            from: $from,
            recipientEmail: $recipientEmail,
            subject: $subject,
            text: \implode("\n", [$fact, '', \sprintf($remedy, $from)]),
            html: $this->chrome->render(\sprintf(
                '<p style="font-size:16px;line-height:1.5;margin:0 0 16px;">%s</p>'
                . '<p style="font-size:13px;line-height:1.5;color:#6b7280;margin:0;">%s</p>',
                $this->chrome->escape($fact),
                $this->chrome->escape(\sprintf($remedy, $from)),
            )),
        );
    }
}
