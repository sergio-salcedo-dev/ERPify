<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Mail;

use Erpify\Iam\Identity\Application\SecondStepNoticeEmailSender;
use Erpify\Iam\Identity\Application\UntoldSecondStepFacts;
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
 * The bodies are PII-free by design — no IP, time, device or name, the administrator alerts included, which do not
 * say whose account locked or was reset, nor who reset it: the audit trail does, for an administrator who signs in to
 * look. The one number any of them carries is how many recovery codes were used, which names nobody and opens
 * nothing. Each states what is certain and points at the monitored security mailbox.
 */
#[AsAlias(SecondStepNoticeEmailSender::class)]
final readonly class SymfonySecondStepNoticeEmailSender implements SecondStepNoticeEmailSender
{
    private const string LOCK_SUBJECT = 'Two-step verification is locked on your ERPify account';

    private const string LIFTED_LOCK_SUBJECT = 'Two-step verification locked on your ERPify account';

    private const string ALERT_SUBJECT = 'Two-step verification locked on an ERPify administrator account';

    private const string CLEARED_SUBJECT = 'Wrong verification codes were entered on your ERPify account';

    private const string RECOVERY_SUBJECT = 'A recovery code was used on your ERPify account';

    private const string RECOVERIES_SUBJECT = 'Recovery codes were used on your ERPify account';

    private const string REPLACED_SUBJECT = 'Your ERPify recovery codes were replaced';

    private const string DISABLED_SUBJECT = 'Two-step verification was turned off on your ERPify account';

    private const string RESET_SUBJECT = 'Two-step verification was reset on your ERPify account';

    private const string RESET_ALERT_SUBJECT = 'Two-step verification reset on an ERPify administrator account';

    private const string THEFT_REMEDY = 'If that was not you, someone holds your password and a code of your second'
        . ' factor. Change your password, and contact %s.';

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
    public function sendLiftedLockNotice(#[SensitiveParameter] string $recipientEmail): void
    {
        $this->deliver(
            $recipientEmail,
            self::LIFTED_LOCK_SUBJECT,
            'Two-step verification on your ERPify account locked after repeated wrong verification codes, and a'
            . ' recovery code has since lifted the lock.',
            'Whoever entered the wrong codes knew your password. If you did not use that recovery code, someone also'
            . ' holds your recovery codes. Change your password, and contact %s.',
        );
    }

    #[Override]
    public function sendAdministratorAlert(#[SensitiveParameter] string $recipientEmail): void
    {
        $this->deliver(
            $recipientEmail,
            self::ALERT_SUBJECT,
            'Two-step verification on an ERPify administrator account locked after repeated wrong codes.',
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
    public function sendRecoveryCodeUsedNotice(#[SensitiveParameter] string $recipientEmail, int $uses): void
    {
        $this->deliver(
            $recipientEmail,
            1 === $uses ? self::RECOVERY_SUBJECT : self::RECOVERIES_SUBJECT,
            $this->recoveryCodesUsed($uses) . ' No used code works again.',
            'If that was not you, someone holds your password and your recovery codes. Contact %s.',
        );
    }

    #[Override]
    public function sendRecoveryCodesReplacedNotice(#[SensitiveParameter] string $recipientEmail): void
    {
        $this->deliver(
            $recipientEmail,
            self::REPLACED_SUBJECT,
            'New recovery codes were issued for your ERPify two-step verification; every earlier code stopped working.',
            self::THEFT_REMEDY,
        );
    }

    #[Override]
    public function sendFactorDisabledNotice(
        #[SensitiveParameter]
        string $recipientEmail,
        UntoldSecondStepFacts $untold,
    ): void {
        $this->deliver(
            $recipientEmail,
            self::DISABLED_SUBJECT,
            $this->withOwedFacts(
                'Two-step verification on your ERPify account was turned off, and its recovery codes with it.',
                $untold,
            ),
            self::THEFT_REMEDY,
        );
    }

    #[Override]
    public function sendFactorResetNotice(
        #[SensitiveParameter]
        string $recipientEmail,
        UntoldSecondStepFacts $untold,
    ): void {
        $this->deliver(
            $recipientEmail,
            self::RESET_SUBJECT,
            $this->withOwedFacts(
                'Two-step verification on your ERPify account was reset, its recovery codes with it, and every session'
                . ' signed in to the account was ended. Turn two-step verification on again from your profile.',
                $untold,
            ),
            $untold->lockedWhenDeleted
                ? 'Change your password now, and contact %s.'
                : 'If you did not ask for this, change your password, and contact %s.',
        );
    }

    #[Override]
    public function sendFactorResetAdministratorAlert(#[SensitiveParameter] string $recipientEmail): void
    {
        $this->deliver(
            $recipientEmail,
            self::RESET_ALERT_SUBJECT,
            'Two-step verification on an ERPify administrator account was reset, and every session signed in to that'
            . ' account was ended.',
            'If no administrator meant to do this, review the audit trail, or contact %s.',
        );
    }

    /**
     * The fact a deleted factor's notice states, followed by what its row still owed the owner when it went: the
     * recovery codes used, and either a lock nobody had been told about or the wrong codes a correct one cleared.
     */
    private function withOwedFacts(string $fact, UntoldSecondStepFacts $untold): string
    {
        $facts = [$fact];

        if (0 < $untold->recoveryCodesUsed) {
            $facts[] = 'Before that: ' . \lcfirst($this->recoveryCodesUsed($untold->recoveryCodesUsed));
        }

        $guessing = match (true) {
            $untold->lockedWhenDeleted => 'Its second step was locked after repeated wrong verification codes, so'
                . ' someone else very likely knows your password.',
            $untold->lockUntold => 'Before that, its second step had locked after repeated wrong verification codes.',
            0 < $untold->clearedFailures => 'Before that, several wrong verification codes had been entered on it.',
            default => null,
        };

        if (null !== $guessing) {
            $facts[] = $guessing;
        }

        return \implode(' ', $facts);
    }

    private function recoveryCodesUsed(int $uses): string
    {
        return 1 === $uses
            ? 'One recovery code of your ERPify two-step verification was used.'
            : \sprintf('%d recovery codes of your ERPify two-step verification were used.', $uses);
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
