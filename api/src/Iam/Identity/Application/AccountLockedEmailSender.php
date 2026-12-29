<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use DateTimeImmutable;
use Erpify\Iam\Identity\Domain\MailRecipient;
use SensitiveParameter;

/**
 * Tells the owner of an identity that it has been temporarily locked after repeated failed sign-ins — and, when the
 * identity held `ADMIN`, tells every other active administrator that an administrator account was.
 *
 * The notice is **detective and nothing more**, and that is a security property rather than a limitation of
 * this port. Its delivery channel is the email address — the same namespace an attacker consumes to trip the
 * lockout in the first place (ADR docs/adr/administrative-recovery-channel.md D1, whose corollary is that no
 * surface but the one delivering a recovery identifier may disclose it). A notice carrying a token, a
 * selector, an unlock link or any other exercisable material would therefore be handing a recovery lever to
 * the compromised namespace. It informs; it grants nothing, and so adds no edge to the recovery graph.
 */
interface AccountLockedEmailSender
{
    public function send(#[SensitiveParameter] MailRecipient $recipient): void;

    /**
     * To the owner of an identity whose lock is over by the time the mail leaves: the latest tripped at `$latestAt`,
     * or at an instant that is not known.
     */
    public function sendPastLockNotice(
        #[SensitiveParameter]
        MailRecipient $recipient,
        ?DateTimeImmutable $latestAt,
    ): void;

    /**
     * To another active administrator: an administrator account was locked, `$lockouts` times since the last alert
     * about it, the latest at `$latestAt` or at an instant that is not known. It names no account — the audit trail
     * does, for an administrator who signs in to look — and, like the owner's notice, carries nothing exercisable.
     */
    public function sendAdministratorAlert(
        #[SensitiveParameter]
        MailRecipient $recipient,
        int $lockouts,
        ?DateTimeImmutable $latestAt,
    ): void;
}
