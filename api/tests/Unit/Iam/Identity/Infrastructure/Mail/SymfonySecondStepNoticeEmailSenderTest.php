<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Infrastructure\Mail;

use Erpify\Iam\Identity\Application\UntoldSecondStepFacts;
use Erpify\Iam\Identity\Domain\MailRecipient;
use Erpify\Iam\Identity\Infrastructure\Mail\SymfonySecondStepNoticeEmailSender;
use Erpify\Tests\Unit\Shared\Mailer\Infrastructure\CapturingMailer;
use Erpify\Tests\Unit\Shared\Mailer\Infrastructure\MailBench;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Email;

/**
 * The second-step notices: static, PII-free, nothing exercisable, and a remedy the reader can follow. The lock
 * notice never sends its owner to change the password first — every password change re-proves the code, which the
 * locked step refuses — while the cleared-refusals notice, whose step is open, does.
 *
 * @internal
 */
#[CoversClass(SymfonySecondStepNoticeEmailSender::class)]
final class SymfonySecondStepNoticeEmailSenderTest extends TestCase
{
    private const string FROM = MailBench::FROM;

    private const string RECIPIENT = 'user@erpify.test';

    private const string RECIPIENT_ID = '0190b0d2-7a51-7a30-9d1c-0f4f5a6b7c8d';

    public function testTheLockNoticeSendsItsOwnerToTheAdministratorBeforeThePassword(): void
    {
        $text = $this->textOf(static function (SymfonySecondStepNoticeEmailSender $sender): void {
            $sender->sendLockNotice(self::recipient());
        });

        $this->assertStringContainsString('Contact ' . self::FROM . ' to unlock the second step', $text);
        $this->assertStringContainsString('then change your password', $text);
        $this->assertStringNotContainsString('Change it', $text, 'a locked step refuses the password change');
    }

    /**
     * A lock a recovery code lifted before the tick is still told, in the past tense: the step is open again, so the
     * owner is sent to change the password, and told what an unknown use of the code would mean.
     */
    public function testTheLiftedLockNoticeTellsTheLockInThePastAndSendsItsOwnerToChangeThePassword(): void
    {
        $email = $this->send(static function (SymfonySecondStepNoticeEmailSender $sender): void {
            $sender->sendLiftedLockNotice(self::recipient());
        });
        $bodies = $email->getTextBody() . $email->getHtmlBody();

        $this->assertSame('Two-step verification locked on your ERPify account', $email->getSubject());
        $this->assertStringContainsString('a recovery code has since lifted the lock', (string) $email->getTextBody());
        $this->assertStringContainsString('Change your password in My profile, and contact ' . self::FROM, $bodies);
        $this->assertStringNotContainsString('to unlock', $bodies);
        $this->assertStringNotContainsString('href', $bodies);
    }

    public function testTheClearedRefusalsNoticeSendsItsOwnerToChangeThePassword(): void
    {
        $text = $this->textOf(static function (SymfonySecondStepNoticeEmailSender $sender): void {
            $sender->sendClearedFailuresNotice(self::recipient());
        });

        $this->assertStringContainsString('Change it in My profile, and contact ' . self::FROM, $text);
    }

    /**
     * The use of recovery codes is told with nothing exercisable in it — no code, no link — and with how many were
     * used, so a notice that reports several uses since the last one says so.
     */
    public function testTheRecoveryCodeNoticeCountsTheUsesAndCarriesNothingExercisable(): void
    {
        $one = $this->send(static function (SymfonySecondStepNoticeEmailSender $sender): void {
            $sender->sendRecoveryCodeUsedNotice(self::recipient(), 1);
        });
        $three = $this->send(static function (SymfonySecondStepNoticeEmailSender $sender): void {
            $sender->sendRecoveryCodeUsedNotice(self::recipient(), 3);
        });
        $bodies = $one->getTextBody() . $one->getHtmlBody();

        $this->assertSame('A recovery code was used on your ERPify account', $one->getSubject());
        $this->assertStringContainsString('One recovery code', $bodies);
        $this->assertSame('Recovery codes were used on your ERPify account', $three->getSubject());
        $this->assertStringContainsString('3 recovery codes', (string) $three->getTextBody());
        $this->assertStringContainsString('Contact ' . self::FROM, $bodies);
        $this->assertStringNotContainsString('href', $bodies);
        $this->assertDoesNotMatchRegularExpression('/[0-9A-Z]{4}-[0-9A-Z]{4}-[0-9A-Z]{4}/', $bodies);
    }

    public function testTheReplacedCodesNoticeSaysTheEarlierCodesStoppedWorking(): void
    {
        $email = $this->send(static function (SymfonySecondStepNoticeEmailSender $sender): void {
            $sender->sendRecoveryCodesReplacedNotice(self::recipient());
        });
        $bodies = $email->getTextBody() . $email->getHtmlBody();

        $this->assertSame('Your ERPify recovery codes were replaced', $email->getSubject());
        $this->assertStringContainsString('every earlier code stopped working', $bodies);
        $this->assertStringNotContainsString('href', $bodies);
    }

    /**
     * The disable notice carries what the deleted row still owed the owner: the codes used, and the guessing a lock
     * or cleared refusals were evidence of.
     */
    public function testTheDisableNoticeCarriesWhatTheRowStillOwed(): void
    {
        $quiet = $this->textOf(static function (SymfonySecondStepNoticeEmailSender $sender): void {
            $sender->sendFactorDisabledNotice(self::recipient(), new UntoldSecondStepFacts(0, 0, false));
        });
        $owed = $this->textOf(static function (SymfonySecondStepNoticeEmailSender $sender): void {
            $sender->sendFactorDisabledNotice(self::recipient(), new UntoldSecondStepFacts(1, 10, true));
        });
        $cleared = $this->textOf(static function (SymfonySecondStepNoticeEmailSender $sender): void {
            $sender->sendFactorDisabledNotice(self::recipient(), new UntoldSecondStepFacts(0, 4, false));
        });

        $this->assertStringContainsString('was turned off', $quiet);
        $this->assertStringNotContainsString('Before that', $quiet);
        $this->assertStringContainsString('one recovery code', $owed);
        $this->assertStringContainsString('had locked', $owed);
        $this->assertStringContainsString('several wrong verification codes', $cleared);
        $this->assertStringContainsString('contact ' . self::FROM, $owed);
    }

    public function testTheAdministratorAlertNamesNobody(): void
    {
        $email = $this->send(static function (SymfonySecondStepNoticeEmailSender $sender): void {
            $sender->sendAdministratorAlert(self::recipient());
        });
        $bodies = $email->getTextBody() . $email->getHtmlBody();

        $this->assertSame('Two-step verification locked on an ERPify administrator account', $email->getSubject());
        $this->assertStringContainsString('Look for this alert in the Audit Logs', $bodies);
        $this->assertStringContainsString('page in Users says whether its second step is still locked', $bodies);
        $this->assertStringNotContainsString('not listed', $bodies);
        $this->assertStringNotContainsString('href', $bodies);
    }

    /**
     * The reset is an act of someone else's — an administrator's or the operator's, so the notice names neither and
     * promises no sign-in the account's own state may refuse. It says every session ended, carries what the deleted
     * row still owed as the disable notice does, and names nobody and opens nothing.
     */
    public function testTheResetNoticeSaysTheSessionsEndedAndCarriesWhatTheRowStillOwed(): void
    {
        $email = $this->send(static function (SymfonySecondStepNoticeEmailSender $sender): void {
            $sender->sendFactorResetNotice(self::recipient(), new UntoldSecondStepFacts(1, 10, true));
        });
        $bodies = $email->getTextBody() . $email->getHtmlBody();

        $this->assertSame('Two-step verification was reset on your ERPify account', $email->getSubject());
        $this->assertStringContainsString('Two-step verification on your ERPify account was reset', $bodies);
        $this->assertStringContainsString('every session signed in to the account was ended', $bodies);
        $this->assertStringNotContainsString('administrator', $bodies);
        $this->assertStringNotContainsString('password alone', $bodies);
        $this->assertStringContainsString('one recovery code', $bodies);
        $this->assertStringContainsString('had locked', $bodies);
        $this->assertStringContainsString('If you did not ask for this', $bodies);
        $this->assertStringContainsString('contact ' . self::FROM, $bodies);
        $this->assertStringNotContainsString('href', $bodies);
    }

    /**
     * A factor that was locked when it was reset tells the owner plainly that someone else very likely knows the
     * password, and to change it now — still with nothing exercisable in the mail.
     */
    public function testTheResetOfALockedFactorTellsTheOwnerToChangeThePasswordNow(): void
    {
        $email = $this->send(static function (SymfonySecondStepNoticeEmailSender $sender): void {
            $sender->sendFactorResetNotice(self::recipient(), new UntoldSecondStepFacts(0, 0, true, true));
        });
        $bodies = $email->getTextBody() . $email->getHtmlBody();

        $this->assertStringContainsString('someone else very likely knows your password', $bodies);
        $this->assertStringContainsString('Change your password now', $bodies);
        $this->assertStringNotContainsString('had locked', $bodies, 'the lock is told once, as the stronger fact');
        $this->assertStringNotContainsString('href', $bodies);
    }

    public function testTheResetAlertNamesNobody(): void
    {
        $email = $this->send(static function (SymfonySecondStepNoticeEmailSender $sender): void {
            $sender->sendFactorResetAdministratorAlert(self::recipient());
        });
        $bodies = $email->getTextBody() . $email->getHtmlBody();

        $this->assertSame('Two-step verification reset on an ERPify administrator account', $email->getSubject());
        $this->assertStringContainsString('look for this alert in the Audit Logs, which names the account', $bodies);
        $this->assertStringNotContainsString('listed there', $bodies, 'a row that is not there says why it is not');
        $this->assertStringNotContainsString('href', $bodies);
        $this->assertStringNotContainsString(self::RECIPIENT, $bodies, 'no address beyond the sender');
    }

    private function textOf(callable $notice): string
    {
        $text = $this->send($notice)->getTextBody();
        $this->assertIsString($text);

        return $text;
    }

    /**
     * @param callable(SymfonySecondStepNoticeEmailSender): void $notice
     */
    private function send(callable $notice): Email
    {
        $mailer = new CapturingMailer();
        $notice(new SymfonySecondStepNoticeEmailSender(
            MailBench::notices($mailer),
            MailBench::sender(),
            MailBench::locale(),
        ));

        $email = $mailer->lastEmail;
        $this->assertInstanceOf(Email::class, $email);

        return $email;
    }

    private static function recipient(): MailRecipient
    {
        return new MailRecipient(self::RECIPIENT_ID, self::RECIPIENT);
    }
}
