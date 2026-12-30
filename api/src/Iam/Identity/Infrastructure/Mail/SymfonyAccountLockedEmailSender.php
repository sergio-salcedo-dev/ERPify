<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Mail;

use DateTimeImmutable;
use DateTimeZone;
use Erpify\Iam\Identity\Application\AccountLockedEmailSender;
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
 * {@see AccountLockedEmailSender} rendered by the shared {@see SecurityNoticeMailer}, like
 * {@see SymfonyPasswordChangedEmailSender} — the repo's other linkless security notice — rather than
 * {@see \Erpify\Shared\Mailer\Infrastructure\SecurityLinkMailer}, whose contract requires a token and a CTA
 * path this mail must not have.
 *
 * **No link of any kind, and that is the invariant, not the styling.** The address this arrives at is the
 * one an attacker uses to trip the lockout, so anything exercisable here would be a recovery lever delivered
 * straight into the compromised namespace.
 *
 * The owner's bodies carry no IP, device or attempt count. None of them serves the owner's next action, and each would
 * widen what a reader of the mailbox learns — including the attacker, if the mailbox is what they hold. The notice of
 * a lock in force carries no instant either, because its own arrival tells it. The notice of a lock that is over does:
 * it may arrive days later, and leaving the instant out would protect nothing the other notice does not already tell.
 *
 * The order of the guidance is the substance: **revoke other sessions first, change the password after.** A
 * live session survives the lockout (`SessionAdmissionGate` weighs only session status and expiry), so an
 * owner already signed in somewhere still holds the one lever no budget gates; rotating first would spend
 * effort on the door while the intruder is inside.
 */
#[AsAlias(AccountLockedEmailSender::class)]
final readonly class SymfonyAccountLockedEmailSender implements AccountLockedEmailSender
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
                subject: new MailPhrase('account_locked.subject'),
                facts: [new MailPhrase('account_locked.fact')],
                contact: new MailPhrase('account_locked.contact', ['contact' => $this->securityFrom->toString()]),
                guidance: new MailPhrase('account_locked.guidance'),
                emphasis: new MailPhrase('account_locked.emphasis'),
            ),
            $recipient->email,
            $this->locale->forPerson($recipient->userId),
        );
    }

    #[Override]
    public function sendPastLockNotice(
        #[SensitiveParameter]
        MailRecipient $recipient,
        ?DateTimeImmutable $latestAt,
    ): void {
        $facts = [new MailPhrase('account_was_locked.fact')];

        if ($latestAt instanceof DateTimeImmutable) {
            $facts[] = new MailPhrase('account_was_locked.latest', ['latest' => $this->inUtc($latestAt)]);
        }

        $this->mailer->send(
            new SecurityNotice(
                subject: new MailPhrase('account_was_locked.subject'),
                facts: $facts,
                contact: new MailPhrase('account_locked.contact', ['contact' => $this->securityFrom->toString()]),
                guidance: new MailPhrase('account_was_locked.guidance'),
                emphasis: new MailPhrase('account_locked.emphasis'),
            ),
            $recipient->email,
            $this->locale->forPerson($recipient->userId),
        );
    }

    /**
     * The alert to the other administrators says what kind of account was locked and nothing about which: no name and
     * no address. The row of the alert itself names it, for an administrator who signs in to look; the lockouts of a
     * person of several organizations are in no trail, so the copy does not send anybody to look for those. It says how
     * many lockouts it stands for and when the latest was, because it can be held for a while behind an earlier one:
     * without them, the news of a second attack would read as the old one again.
     */
    #[Override]
    public function sendAdministratorAlert(
        #[SensitiveParameter]
        MailRecipient $recipient,
        int $lockouts,
        ?DateTimeImmutable $latestAt,
    ): void {
        $occurrences = $latestAt instanceof DateTimeImmutable
            ? new MailPhrase('administrator_locked.occurrences', [
                'lockouts' => $lockouts,
                'latest' => $this->inUtc($latestAt),
            ])
            : new MailPhrase('administrator_locked.occurrences_undated', ['lockouts' => $lockouts]);

        $this->mailer->send(
            new SecurityNotice(
                subject: new MailPhrase('administrator_locked.subject'),
                facts: [new MailPhrase('administrator_locked.fact'), $occurrences],
                contact: new MailPhrase('administrator_locked.contact', ['contact' => $this->securityFrom->toString()]),
            ),
            $recipient->email,
            $this->locale->forPerson($recipient->userId),
        );
    }

    /** Written alike in every language, and in UTC, as the clock of whoever reads it is not known here. */
    private function inUtc(DateTimeImmutable $instant): string
    {
        return $instant->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i');
    }
}
