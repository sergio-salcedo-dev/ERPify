<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Infrastructure\Mail;

use Closure;
use DateTimeImmutable;
use Erpify\Iam\Identity\Domain\MailRecipient;
use Erpify\Iam\Identity\Infrastructure\Mail\SymfonyAccountLockedEmailSender;
use Erpify\Shared\Mailer\Infrastructure\DeliverableSecurityTransport;
use Erpify\Shared\Mailer\Infrastructure\SecurityMailerMisconfigured;
use Erpify\Tests\Unit\Shared\Mailer\Infrastructure\CapturingMailer;
use Erpify\Tests\Unit\Shared\Mailer\Infrastructure\MailBench;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * The rendered lockout notice.
 *
 * **The linklessness is the whole security argument, not the styling**, and this file is the only thing that
 * can falsify it. The notice is delivered over the email namespace an attacker already consumes to trip the
 * lock, so by the recovery-channel ADR it may carry nothing exercisable; "it adds no edge to the recovery
 * graph" is derived from that and from nothing else. Without these assertions, adding an unlock link ships
 * with every other test in the tree green.
 *
 * @internal
 */
#[CoversClass(SymfonyAccountLockedEmailSender::class)]
final class SymfonyAccountLockedEmailSenderTest extends TestCase
{
    private const string FROM = MailBench::FROM;

    private const string RECIPIENT = 'locked@erpify.test';

    private const string RECIPIENT_ID = '0190b0d2-7a51-7a30-9d1c-0f4f5a6b7c8d';

    public function testSetsTheSecurityEnvelope(): void
    {
        $email = $this->send();

        $this->assertSame('Your ERPify account has been temporarily locked', $email->getSubject());
        $this->assertSame([self::FROM], $this->addresses($email->getFrom()));
        $this->assertSame([self::RECIPIENT], $this->addresses($email->getTo()));
    }

    public function testTheBodyCarriesNothingExercisable(): void
    {
        $email = $this->send();
        $html = $email->getHtmlBody();
        $text = $email->getTextBody();

        $this->assertIsString($html);
        $this->assertIsString($text);

        // No anchor, no button, no URL of any kind — in either part. The shared chrome's <style> block still
        // names .erpify-btn; the invariant is that no link ELEMENT and no address are rendered.
        foreach ([$html, $text] as $body) {
            $this->assertStringNotContainsString('href', $body);
            $this->assertStringNotContainsString('http', $body);
        }

        $this->assertStringNotContainsString('<a ', $html);
        $this->assertStringNotContainsString('token', \strtolower($html));
    }

    /**
     * The substance the notice is allowed to carry: the fact, that it self-heals, and the ORDER to recover in.
     * Rotating a password before evicting the other sessions leaves an attacker holding a live session, so the
     * ordering is the one actionable thing here — and it is guidance, never a lever this mail hands over.
     */
    public function testTheBodyStatesTheFactAndTheRecoveryOrder(): void
    {
        $text = $this->send()->getTextBody();

        $this->assertIsString($text);
        $this->assertStringContainsString('temporarily locked', $text);
        $this->assertStringContainsString('unlocks again on its own', $text);
        $this->assertStringContainsString('sign out other devices first, then change your password', $text);
        $this->assertStringContainsString('Contact ' . self::FROM, $text);
    }

    /**
     * The body names no attempt count, no source address and no timestamp. Each would tell whoever received
     * the mail — including an attacker who has the mailbox — something about the traffic that drove the lock.
     */
    public function testTheBodyDescribesNeitherTheAttemptsNorTheirOrigin(): void
    {
        $email = $this->send();
        $text = $email->getTextBody();

        $this->assertIsString($text);
        $this->assertStringNotContainsString('10', $text);
        $this->assertStringNotContainsString('15 minutes', $text);
        $this->assertStringNotContainsString(self::RECIPIENT, $text, 'The recipient is the envelope, not copy.');
        $this->assertMatchesRegularExpression('/^[^0-9]*$/', $text, 'No count, duration, IP or timestamp.');
    }

    /**
     * The other administrators are told what kind of account was locked, how often and when last, and nothing about
     * which: no address and no link — the audit trail names the account of the alert, for one who signs in to look.
     */
    public function testTheAdministratorAlertNamesNoAccountAndCarriesNothingExercisable(): void
    {
        $email = $this->send(static function (SymfonyAccountLockedEmailSender $sender): void {
            $sender->sendAdministratorAlert(
                new MailRecipient(self::RECIPIENT_ID, self::RECIPIENT),
                3,
                new DateTimeImmutable('2041-03-07T23:15:20-05:00'),
            );
        });
        $text = $email->getTextBody();
        $html = $email->getHtmlBody();

        $this->assertIsString($text);
        $this->assertIsString($html);
        $line = \preg_replace('/\s+/', ' ', $text) ?? '';
        $this->assertSame('An ERPify administrator account was temporarily locked', $email->getSubject());
        $this->assertSame([self::RECIPIENT], $this->addresses($email->getTo()));
        $this->assertStringContainsString(
            'look for this alert in the Audit Logs, which names the account. Contact ' . self::FROM,
            $line,
        );
        $this->assertStringNotContainsString('not listed', $line);
        $this->assertStringContainsString('stands for 3 lockouts, the latest on 2041-03-08 04:15 UTC.', $line);
        $this->assertStringNotContainsString(self::RECIPIENT, $text);

        foreach ([$html, $text] as $body) {
            $this->assertStringNotContainsString('href', $body);
            $this->assertStringNotContainsString('http', $body);
        }
    }

    /** A lock that is over is told as one: the notice of a lock in force says it will lift, which it already did. */
    public function testTheNoticeOfALockThatIsOverSaysSo(): void
    {
        $email = $this->send(static function (SymfonyAccountLockedEmailSender $sender): void {
            $sender->sendPastLockNotice(
                new MailRecipient(self::RECIPIENT_ID, self::RECIPIENT),
                new DateTimeImmutable('2041-03-07T23:15:20-05:00'),
            );
        });
        $text = $email->getTextBody();

        $this->assertIsString($text);
        $this->assertSame('Your ERPify account was temporarily locked', $email->getSubject());
        $this->assertStringContainsString('It is no longer locked.', $text);
        $this->assertStringNotContainsString('unlocks again', $text);
        $latest = 'The latest lock was on 2041-03-08 04:15 UTC.';
        $line = \preg_replace('/\s+/', ' ', $text) ?? '';
        $this->assertStringContainsString($latest, $line);
        $this->assertStringContainsString(
            'sign in, review your active sessions and sign out other devices first, then change your password in My '
            . 'profile.',
            $line,
        );
        $this->assertMatchesRegularExpression(
            '/^[^0-9]*$/',
            \str_replace($latest, '', $line),
            'No count, duration or IP.',
        );
    }

    /** A sentence about an instant nobody kept is left out, never filled with another instant. */
    public function testTheNoticeOfAPastLockOfUnknownInstantNamesNone(): void
    {
        $text = $this->send(static function (SymfonyAccountLockedEmailSender $sender): void {
            $sender->sendPastLockNotice(new MailRecipient(self::RECIPIENT_ID, self::RECIPIENT), null);
        })->getTextBody();

        $this->assertIsString($text);
        $this->assertStringNotContainsString('latest lock', $text);
        $this->assertMatchesRegularExpression('/^[^0-9]*$/', $text);
    }

    /** The transport guard runs before anything is composed, so a discarding deploy never reaches the mailer. */
    public function testItRefusesToComposeOverADiscardingTransport(): void
    {
        $mailer = new CapturingMailer();
        $sender = new SymfonyAccountLockedEmailSender(
            MailBench::notices($mailer, new DeliverableSecurityTransport('null://null', 'prod')),
            MailBench::sender(),
            MailBench::locale(),
        );

        try {
            $sender->send(new MailRecipient(self::RECIPIENT_ID, self::RECIPIENT));
            $this->fail('A discarding transport must refuse rather than report a send that did not happen.');
        } catch (SecurityMailerMisconfigured) {
            $this->assertNotInstanceOf(Email::class, $mailer->lastEmail);
        }
    }

    /**
     * @param (Closure(SymfonyAccountLockedEmailSender): void)|null $act the send to make; the owner's notice by default
     */
    private function send(?Closure $act = null): Email
    {
        $mailer = new CapturingMailer();
        $sender = new SymfonyAccountLockedEmailSender(
            MailBench::notices($mailer),
            MailBench::sender(),
            MailBench::locale(),
        );

        $act ??= static function (SymfonyAccountLockedEmailSender $sender): void {
            $sender->send(new MailRecipient(self::RECIPIENT_ID, self::RECIPIENT));
        };
        $act($sender);

        $email = $mailer->lastEmail;
        $this->assertInstanceOf(Email::class, $email);

        return $email;
    }

    /**
     * @param Address[] $addresses
     *
     * @return list<string>
     */
    private function addresses(array $addresses): array
    {
        return \array_map(static fn (Address $address): string => $address->getAddress(), \array_values($addresses));
    }
}
