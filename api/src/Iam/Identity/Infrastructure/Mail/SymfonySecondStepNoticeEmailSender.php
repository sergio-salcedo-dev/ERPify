<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Mail;

use Erpify\Iam\Identity\Application\SecondStepNoticeEmailSender;
use Erpify\Iam\Identity\Application\UntoldSecondStepFacts;
use Erpify\Iam\Identity\Domain\MailRecipient;
use Erpify\Shared\Mailer\Application\MailLocale;
use Erpify\Shared\Mailer\Application\MailPhrase;
use Erpify\Shared\Mailer\Infrastructure\SecurityNotice;
use Erpify\Shared\Mailer\Infrastructure\SecurityNoticeMailer;
use Erpify\Shared\Mailer\Infrastructure\SecuritySenderAddress;
use Override;
use SensitiveParameter;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * {@see SecondStepNoticeEmailSender} rendered by the shared {@see SecurityNoticeMailer}, the shape of
 * {@see SymfonySecondFactorEnabledEmailSender}: no link, no CTA, no token, and nothing that could act on the account
 * from the mail itself.
 *
 * The bodies are PII-free by design — no IP, time, device or name, the administrator alerts included, which do not say
 * whose account locked or was reset, nor who reset it. An administrator who signs in to look finds the row of the alert
 * itself, which names the account; the lock of a person of several organizations is in no trail, so the copy never
 * sends anybody to look for that. The one number any of
 * them carries is how many recovery codes were used, which names nobody and opens nothing. Each states what is certain
 * and points at the monitored security mailbox.
 */
#[AsAlias(SecondStepNoticeEmailSender::class)]
final readonly class SymfonySecondStepNoticeEmailSender implements SecondStepNoticeEmailSender
{
    public function __construct(
        private SecurityNoticeMailer $mailer,
        private SecuritySenderAddress $securityFrom,
        private MailLocale $locale,
    ) {
    }

    #[Override]
    public function sendLockNotice(#[SensitiveParameter] MailRecipient $recipient): void
    {
        $this->deliver($recipient, new SecurityNotice(
            subject: new MailPhrase('second_step.locked.subject'),
            facts: [new MailPhrase('second_step.locked.fact')],
            contact: new MailPhrase('second_step.locked.contact', ['contact' => $this->contact()]),
        ));
    }

    #[Override]
    public function sendLiftedLockNotice(#[SensitiveParameter] MailRecipient $recipient): void
    {
        $this->deliver($recipient, new SecurityNotice(
            subject: new MailPhrase('second_step.lifted.subject'),
            facts: [new MailPhrase('second_step.lifted.fact')],
            contact: new MailPhrase('second_step.lifted.contact', ['contact' => $this->contact()]),
        ));
    }

    #[Override]
    public function sendAdministratorAlert(#[SensitiveParameter] MailRecipient $recipient): void
    {
        $this->deliver($recipient, new SecurityNotice(
            subject: new MailPhrase('second_step.administrator_locked.subject'),
            facts: [new MailPhrase('second_step.administrator_locked.fact')],
            contact: new MailPhrase('second_step.administrator_locked.contact', ['contact' => $this->contact()]),
        ));
    }

    #[Override]
    public function sendClearedFailuresNotice(#[SensitiveParameter] MailRecipient $recipient): void
    {
        $this->deliver($recipient, new SecurityNotice(
            subject: new MailPhrase('second_step.cleared.subject'),
            facts: [new MailPhrase('second_step.cleared.fact')],
            contact: new MailPhrase('second_step.cleared.contact', ['contact' => $this->contact()]),
        ));
    }

    #[Override]
    public function sendRecoveryCodeUsedNotice(#[SensitiveParameter] MailRecipient $recipient, int $uses): void
    {
        $this->deliver($recipient, new SecurityNotice(
            subject: 1 === $uses
                ? new MailPhrase('second_step.recovery_code_used.subject')
                : new MailPhrase('second_step.recovery_code_used.subject_several'),
            facts: [new MailPhrase('second_step.recovery_code_used.fact', ['uses' => $uses])],
            contact: new MailPhrase('second_step.recovery_code_used.contact', ['contact' => $this->contact()]),
        ));
    }

    #[Override]
    public function sendRecoveryCodesReplacedNotice(#[SensitiveParameter] MailRecipient $recipient): void
    {
        $this->deliver($recipient, new SecurityNotice(
            subject: new MailPhrase('second_step.recovery_codes_replaced.subject'),
            facts: [new MailPhrase('second_step.recovery_codes_replaced.fact')],
            contact: $this->theftRemedy(),
        ));
    }

    #[Override]
    public function sendFactorDisabledNotice(
        #[SensitiveParameter]
        MailRecipient $recipient,
        UntoldSecondStepFacts $untold,
    ): void {
        $this->deliver($recipient, new SecurityNotice(
            subject: new MailPhrase('second_step.disabled.subject'),
            facts: [new MailPhrase('second_step.disabled.fact'), ...$this->owedFacts($untold)],
            contact: $this->theftRemedy(),
        ));
    }

    #[Override]
    public function sendFactorResetNotice(
        #[SensitiveParameter]
        MailRecipient $recipient,
        UntoldSecondStepFacts $untold,
    ): void {
        $this->deliver($recipient, new SecurityNotice(
            subject: new MailPhrase('second_step.reset.subject'),
            // What to do comes last: an owed fact opens with "Before that", and means the reset.
            facts: [
                new MailPhrase('second_step.reset.fact'),
                ...$this->owedFacts($untold),
                new MailPhrase('second_step.reset.again'),
            ],
            contact: $untold->lockedWhenDeleted
                ? new MailPhrase('second_step.reset.contact_locked', ['contact' => $this->contact()])
                : new MailPhrase('second_step.reset.contact', ['contact' => $this->contact()]),
        ));
    }

    #[Override]
    public function sendFactorResetAdministratorAlert(#[SensitiveParameter] MailRecipient $recipient): void
    {
        $this->deliver($recipient, new SecurityNotice(
            subject: new MailPhrase('second_step.administrator_reset.subject'),
            facts: [new MailPhrase('second_step.administrator_reset.fact')],
            contact: new MailPhrase('second_step.administrator_reset.contact', ['contact' => $this->contact()]),
        ));
    }

    /**
     * What a deleted factor's row still owed the owner when it went: the recovery codes used, and either a lock nobody
     * had been told about or the wrong codes a correct one cleared.
     *
     * @return list<MailPhrase>
     */
    private function owedFacts(UntoldSecondStepFacts $untold): array
    {
        $facts = [];

        if (0 < $untold->recoveryCodesUsed) {
            $facts[] = new MailPhrase('second_step.owed.recovery_codes', ['uses' => $untold->recoveryCodesUsed]);
        }

        $guessing = match (true) {
            $untold->lockedWhenDeleted => new MailPhrase('second_step.owed.locked_when_deleted'),
            $untold->lockUntold => new MailPhrase('second_step.owed.lock'),
            0 < $untold->clearedFailures => new MailPhrase('second_step.owed.cleared'),
            default => null,
        };

        return $guessing instanceof MailPhrase ? [...$facts, $guessing] : $facts;
    }

    /** The end of both notices of a credential act its owner may not have made. */
    private function theftRemedy(): MailPhrase
    {
        return new MailPhrase('second_step.theft', ['contact' => $this->contact()]);
    }

    private function contact(): string
    {
        return $this->securityFrom->toString();
    }

    private function deliver(#[SensitiveParameter] MailRecipient $recipient, SecurityNotice $notice): void
    {
        $this->mailer->send($notice, $recipient->email, $this->locale->forPerson($recipient->userId));
    }
}
