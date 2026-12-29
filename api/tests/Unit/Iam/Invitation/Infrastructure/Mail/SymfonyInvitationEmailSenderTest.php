<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Invitation\Infrastructure\Mail;

use Erpify\Iam\Invitation\Infrastructure\Mail\SymfonyInvitationEmailSender;
use Erpify\Shared\I18n\Domain\Locale;
use Erpify\Shared\Mailer\Application\MailLocale;
use Erpify\Tests\Double\I18n\FixedRecipientLocale;
use Erpify\Tests\Unit\Shared\Mailer\Infrastructure\CapturingMailer;
use Erpify\Tests\Unit\Shared\Mailer\Infrastructure\MailBench;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Mime\Email;

/**
 * @internal
 */
#[CoversClass(SymfonyInvitationEmailSender::class)]
final class SymfonyInvitationEmailSenderTest extends TestCase
{
    private const string LINK = MailBench::APP . '/accept-invitation?token=id.secret';

    /** Nobody is looked up: an invitee has no account to have chosen a language in. */
    #[DataProvider('provideAnInviteeIsWrittenToInTheInstallationsLanguageCases')]
    public function testAnInviteeIsWrittenToInTheInstallationsLanguage(
        Locale $installation,
        string $subject,
        string ...$sentences,
    ): void {
        $languages = new FixedRecipientLocale(Locale::EN === $installation ? Locale::ES : Locale::EN);
        $mailer = new CapturingMailer();

        (new SymfonyInvitationEmailSender(
            MailBench::links($mailer),
            new MailLocale($languages, new NullLogger(), $installation->value),
        ))->send('invitee@erpify.test', 'Obras & <b>Sur</b>', 'id.secret');

        $email = $mailer->lastEmail;
        $this->assertInstanceOf(Email::class, $email);
        $html = $email->getHtmlBody();
        $this->assertIsString($html);

        $this->assertSame([], $languages->askedAbout);
        $this->assertSame($subject, $email->getSubject());
        $this->assertStringContainsString('<html lang="' . $installation->value . '">', $html);
        $this->assertStringContainsString('href="' . self::LINK . '"', $html);
        $this->assertStringContainsString("\n" . self::LINK . "\n", (string) $email->getTextBody());

        // The name is whatever the organization calls itself, so in the page it is text and never markup.
        $this->assertStringContainsString('Obras &amp; &lt;b&gt;Sur&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('<b>Sur</b>', $html);
        $this->assertStringNotContainsString('Obras', $subject);

        foreach ($sentences as $sentence) {
            $this->assertStringContainsString($sentence, $email->getTextBody() . $html);
        }
    }

    /**
     * @return iterable<string, array{0: Locale, 1: string, 2: string, 3: string, 4: string, 5: string}>
     */
    public static function provideAnInviteeIsWrittenToInTheInstallationsLanguageCases(): iterable
    {
        yield 'en' => [
            Locale::EN,
            'Your ERPify invitation',
            'You have been invited to join Obras & <b>Sur</b> on ERPify.',
            'Open this link to accept the invitation:',
            'Accept invitation',
            'If the button does not work, copy and paste this address into your browser:',
        ];
        yield 'es' => [
            Locale::ES,
            'Tu invitación a ERPify',
            'Te han invitado a unirte a Obras & <b>Sur</b> en ERPify.',
            'Abre este enlace para aceptar la invitación:',
            'Aceptar la invitación',
            'Si el botón no funciona, copia esta dirección y pégala en tu navegador:',
        ];
    }
}
