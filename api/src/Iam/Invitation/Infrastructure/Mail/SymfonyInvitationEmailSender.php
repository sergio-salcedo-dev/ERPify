<?php

declare(strict_types=1);

namespace Erpify\Iam\Invitation\Infrastructure\Mail;

use Erpify\Iam\Invitation\Application\InvitationEmailSender;
use Erpify\Shared\Mailer\Application\MailLocale;
use Erpify\Shared\Mailer\Application\MailPhrase;
use Erpify\Shared\Mailer\Infrastructure\SecurityLinkEmailContent;
use Erpify\Shared\Mailer\Infrastructure\SecurityLinkMailer;
use Override;
use SensitiveParameter;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * {@see InvitationEmailSender} backed by the shared {@see SecurityLinkMailer}: only the invitation copy and the
 * `accept-invitation` route live here — the bulletproof-link HTML/text scaffold (the same one the password-reset
 * email uses) is rendered once in the shared mailer. The raw token rides only in the emailed URL, never in a log
 * or event.
 *
 * It names the organization that invites, which the page of the link cannot do before the reader has proven anything,
 * and says nothing that depends on whether the address has an account: nobody asked, and the mail is not to tell.
 *
 * It goes out in the installation's language: an invitee has not signed in yet, so has chosen none, and the language
 * of whoever invited them is not theirs.
 */
#[AsAlias(InvitationEmailSender::class)]
final readonly class SymfonyInvitationEmailSender implements InvitationEmailSender
{
    public function __construct(private SecurityLinkMailer $mailer, private MailLocale $locale)
    {
    }

    #[Override]
    public function send(
        #[SensitiveParameter]
        string $recipientEmail,
        string $organizationName,
        #[SensitiveParameter]
        string $acceptToken,
    ): void {
        $this->mailer->send(
            $this->content($organizationName),
            $recipientEmail,
            $acceptToken,
            $this->locale->forInstallation(),
        );
    }

    private function content(string $organizationName): SecurityLinkEmailContent
    {
        return new SecurityLinkEmailContent(
            path: '/accept-invitation',
            subject: new MailPhrase('invitation.subject'),
            lead: new MailPhrase('invitation.lead', ['organization' => $organizationName]),
            instruction: new MailPhrase('invitation.instruction'),
            detail: new MailPhrase('invitation.detail'),
            action: new MailPhrase('invitation.action'),
            ignore: new MailPhrase('invitation.ignore'),
        );
    }
}
