<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Infrastructure\Mail;

use Erpify\Iam\Identity\Domain\MailRecipient;
use Erpify\Iam\Identity\Infrastructure\Mail\SymfonyPasswordResetEmailSender;
use Erpify\Tests\Unit\Shared\Mailer\Infrastructure\CapturingMailer;
use Erpify\Tests\Unit\Shared\Mailer\Infrastructure\MailBench;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Email;

/**
 * @internal
 */
#[CoversClass(SymfonyPasswordResetEmailSender::class)]
final class SymfonyPasswordResetEmailSenderTest extends TestCase
{
    private const string RECIPIENT = 'user@erpify.test';

    private const string RECIPIENT_ID = '0190b0d2-7a51-7a30-9d1c-0f4f5a6b7c8d';

    private const string TOKEN = 'tokenid.secret';

    private const string EXPECTED_LINK = 'https://app.erpify.test/reset-password?token=tokenid.secret';

    public function testRendersTheEnglishResetCopyAroundTheEmailedLink(): void
    {
        $email = $this->send();
        $text = $email->getTextBody();
        $html = $email->getHtmlBody();

        $this->assertSame('Reset your ERPify password', $email->getSubject());
        $this->assertIsString($text);
        $this->assertIsString($html);

        // The English copy wraps the single reset link in both the text and HTML bodies.
        $this->assertStringContainsString('You requested to reset your ERPify password.', $text);
        $this->assertStringContainsString(self::EXPECTED_LINK, $text);
        $this->assertStringContainsString('your password will not change.', $text);
        $this->assertStringContainsString('You requested to reset your ERPify password.', $html);
        $this->assertStringContainsString('Reset password', $html);
        $this->assertStringContainsString('href="' . self::EXPECTED_LINK . '"', $html);
    }

    private function send(): Email
    {
        $mailer = new CapturingMailer();
        $sender = new SymfonyPasswordResetEmailSender(
            MailBench::links($mailer),
            MailBench::locale(),
        );

        $sender->send(new MailRecipient(self::RECIPIENT_ID, self::RECIPIENT), self::TOKEN);

        $email = $mailer->lastEmail;
        $this->assertInstanceOf(Email::class, $email);

        return $email;
    }
}
