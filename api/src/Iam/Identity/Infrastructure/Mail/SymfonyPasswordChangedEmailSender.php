<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Mail;

use Erpify\Iam\Identity\Application\PasswordChangedEmailSender;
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
 * {@see PasswordChangedEmailSender} rendered by the shared {@see SecurityNoticeMailer}. Deliberately
 * NOT a {@see \Erpify\Shared\Mailer\Infrastructure\SecurityLinkMailer} caller: this notification has no link,
 * no CTA and no token, and bending the link-centric contract around an empty token would put the invitation
 * and reset emails at regression risk for a mail that shares only the chrome.
 *
 * The body is static and PII-free by design — no IP, timestamp or device: interpolating request context here
 * would drag it into the triggering domain event and its durable `event_store` row. "Wasn't you?" is answered
 * by the monitored security mailbox in the copy instead.
 *
 * It states the credential change and nothing else, because nothing else is certain at the moment of sending.
 * Not that open sessions were closed: the eager teardown is best-effort and swallows its failures, so the
 * app's own session rows can stay `ACTIVE` while the mail says otherwise. And not that the old password
 * stopped working: no constraint requires the new credential to differ from the old one, so a reset to the
 * same password would make that sentence false in the very run it is sent.
 *
 * What it may say is what the two recovery paths guarantee on their own: redeeming the recovery secret evicts
 * every other session atomically with its consumption, and a reset revokes them best effort after commit,
 * backed by the credential change de-authenticating them natively — so "either one signs every other device
 * out" is a property of the path the reader is told to take, never a report on this change.
 */
#[AsAlias(PasswordChangedEmailSender::class)]
final readonly class SymfonyPasswordChangedEmailSender implements PasswordChangedEmailSender
{
    public function __construct(
        private SecurityNoticeMailer $mailer,
        private SecuritySenderAddress $securityFrom,
        private MailLocale $locale,
    ) {
    }

    #[Override]
    public function send(#[SensitiveParameter] MailRecipient $recipient): void
    {
        $this->mailer->send(
            new SecurityNotice(
                subject: new MailPhrase('password_changed.subject'),
                facts: [new MailPhrase('password_changed.fact')],
                contact: new MailPhrase('password_changed.contact', ['contact' => $this->securityFrom->toString()]),
                guidance: new MailPhrase('password_changed.guidance'),
                emphasis: new MailPhrase('password_changed.emphasis'),
            ),
            $recipient->email,
            $this->locale->forPerson($recipient->userId),
        );
    }
}
