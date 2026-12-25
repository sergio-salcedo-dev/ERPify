<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Mail;

use Erpify\Iam\Identity\Application\SecondFactorEnabledEmailSender;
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
 * {@see SecondFactorEnabledEmailSender} rendered by the shared {@see SecurityNoticeMailer}, the shape of
 * {@see SymfonyPasswordChangedEmailSender}: no link, no CTA, no token, and nothing that could finish or undo the
 * change from the mail itself.
 *
 * The body is static and PII-free by design — no IP, timestamp, device or authenticator name. It states the one
 * certain fact: two-step verification is now on. Not that the other devices were signed out: that teardown is
 * best-effort and swallows its failures, so the mail could otherwise claim what did not happen. "Wasn't you?" is
 * answered by the monitored security mailbox alone: whoever enabled it held the password, and once the second step
 * guards every sign-in path neither the recovery secret nor a reset gets past a factor the owner does not hold, so
 * pointing the owner at them would send them to a door that is shut.
 */
#[AsAlias(SecondFactorEnabledEmailSender::class)]
final readonly class SymfonySecondFactorEnabledEmailSender implements SecondFactorEnabledEmailSender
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
                subject: new MailPhrase('second_factor_enabled.subject'),
                facts: [new MailPhrase('second_factor_enabled.fact')],
                contact: new MailPhrase(
                    'second_factor_enabled.contact',
                    ['contact' => $this->securityFrom->toString()],
                ),
            ),
            $recipient->email,
            $this->locale->forPerson($recipient->userId),
        );
    }
}
