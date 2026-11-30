<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Infrastructure\Mail;

use Erpify\Iam\Identity\Infrastructure\Mail\SymfonySecondStepNoticeEmailSender;
use Erpify\Shared\Mailer\Infrastructure\BulletproofEmailChrome;
use Erpify\Shared\Mailer\Infrastructure\DeliverableSecurityTransport;
use Erpify\Shared\Mailer\Infrastructure\RedactingMailer;
use Erpify\Shared\Mailer\Infrastructure\SecuritySenderAddress;
use Erpify\Tests\Unit\Shared\Mailer\Infrastructure\CapturingMailer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Email;

/**
 * The three second-step notices: static, PII-free, nothing exercisable, and a remedy the reader can follow. The lock
 * notice never sends its owner to change the password first — every password change re-proves the code, which the
 * locked step refuses — while the cleared-refusals notice, whose step is open, does.
 *
 * @internal
 */
#[CoversClass(SymfonySecondStepNoticeEmailSender::class)]
final class SymfonySecondStepNoticeEmailSenderTest extends TestCase
{
    private const string FROM = 'seguridad@erpify.test';

    private const string RECIPIENT = 'user@erpify.test';

    public function testTheLockNoticeSendsItsOwnerToTheAdministratorBeforeThePassword(): void
    {
        $text = $this->textOf(static function (SymfonySecondStepNoticeEmailSender $sender): void {
            $sender->sendLockNotice(self::RECIPIENT);
        });

        $this->assertStringContainsString('Contact ' . self::FROM . ' to unlock the second step', $text);
        $this->assertStringContainsString('then change your password', $text);
        $this->assertStringNotContainsString('Change it', $text, 'a locked step refuses the password change');
    }

    public function testTheClearedRefusalsNoticeSendsItsOwnerToChangeThePassword(): void
    {
        $text = $this->textOf(static function (SymfonySecondStepNoticeEmailSender $sender): void {
            $sender->sendClearedFailuresNotice(self::RECIPIENT);
        });

        $this->assertStringContainsString('Change it, and contact ' . self::FROM, $text);
    }

    /**
     * The use of a recovery code is told with nothing exercisable in it: no code, no link, no count.
     */
    public function testTheRecoveryCodeNoticeCarriesNothingExercisable(): void
    {
        $email = $this->send(static function (SymfonySecondStepNoticeEmailSender $sender): void {
            $sender->sendRecoveryCodeUsedNotice(self::RECIPIENT);
        });
        $bodies = $email->getTextBody() . $email->getHtmlBody();

        $this->assertSame('A recovery code was used on your ERPify account', $email->getSubject());
        $this->assertStringContainsString('Contact ' . self::FROM, $bodies);
        $this->assertStringNotContainsString('href', $bodies);
        $this->assertDoesNotMatchRegularExpression('/[0-9A-Z]{4}-[0-9A-Z]{4}-[0-9A-Z]{4}/', $bodies);
    }

    public function testTheAdministratorAlertNamesNobody(): void
    {
        $email = $this->send(static function (SymfonySecondStepNoticeEmailSender $sender): void {
            $sender->sendAdministratorAlert(self::RECIPIENT);
        });
        $bodies = $email->getTextBody() . $email->getHtmlBody();

        $this->assertSame('Two-step verification locked on an ERPify administrator account', $email->getSubject());
        $this->assertStringContainsString('Review the audit trail', $bodies);
        $this->assertStringNotContainsString('href', $bodies);
    }

    /**
     * @param callable(SymfonySecondStepNoticeEmailSender): void $notice
     */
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
            new RedactingMailer($mailer),
            new SecuritySenderAddress(self::FROM, 'dev'),
            new BulletproofEmailChrome(),
            new DeliverableSecurityTransport('smtp://localhost', 'dev'),
        ));

        $email = $mailer->lastEmail;
        $this->assertInstanceOf(Email::class, $email);

        return $email;
    }
}
