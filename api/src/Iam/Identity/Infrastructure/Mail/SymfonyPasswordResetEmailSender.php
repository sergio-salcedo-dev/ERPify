<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Mail;

use Erpify\Iam\Identity\Application\PasswordResetEmailSender;
use Erpify\Iam\Identity\Domain\MailRecipient;
use Erpify\Shared\Mailer\Application\MailLocale;
use Erpify\Shared\Mailer\Application\MailPhrase;
use Erpify\Shared\Mailer\Infrastructure\SecurityLinkEmailContent;
use Erpify\Shared\Mailer\Infrastructure\SecurityLinkMailer;
use Override;
use SensitiveParameter;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * {@see PasswordResetEmailSender} backed by the shared {@see SecurityLinkMailer}: only the reset copy and the
 * `reset-password` route live here — the bulletproof-link HTML/text scaffold (the same one the invitation email
 * uses) is rendered once in the shared mailer. The raw token rides only in the emailed URL, never in a log or
 * event.
 */
#[AsAlias(PasswordResetEmailSender::class)]
final readonly class SymfonyPasswordResetEmailSender implements PasswordResetEmailSender
{
    public function __construct(private SecurityLinkMailer $mailer, private MailLocale $locale)
    {
    }

    #[Override]
    public function send(
        #[SensitiveParameter]
        MailRecipient $recipient,
        #[SensitiveParameter]
        string $resetToken,
    ): void {
        $this->mailer->send(
            $this->content(),
            $recipient->email,
            $resetToken,
            $this->locale->forPerson($recipient->userId),
        );
    }

    private function content(): SecurityLinkEmailContent
    {
        return new SecurityLinkEmailContent(
            path: '/reset-password',
            subject: new MailPhrase('password_reset.subject'),
            lead: new MailPhrase('password_reset.lead'),
            instruction: new MailPhrase('password_reset.instruction'),
            detail: new MailPhrase('password_reset.detail'),
            action: new MailPhrase('password_reset.action'),
            ignore: new MailPhrase('password_reset.ignore'),
            consequence: new MailPhrase('password_reset.consequence'),
        );
    }
}
