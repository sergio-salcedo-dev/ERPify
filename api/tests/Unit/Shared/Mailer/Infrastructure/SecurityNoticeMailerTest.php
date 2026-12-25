<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Mailer\Infrastructure;

use Erpify\Shared\I18n\Domain\Locale;
use Erpify\Shared\Mailer\Application\MailPhrase;
use Erpify\Shared\Mailer\Infrastructure\SecurityNotice;
use Erpify\Shared\Mailer\Infrastructure\SecurityNoticeMailer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Email;

/**
 * @internal
 */
#[CoversClass(SecurityNoticeMailer::class)]
#[CoversClass(SecurityNotice::class)]
final class SecurityNoticeMailerTest extends TestCase
{
    /** Markup, and ICU syntax: an argument is a value in both languages, never part of the sentence that holds it. */
    private const string HOSTILE = '<a href="https://evil.test">{contact}</a>';

    #[DataProvider('provideAnArgumentIsEscapedInTheHtmlAndPlainInTheTextCases')]
    public function testAnArgumentIsEscapedInTheHtmlAndPlainInTheText(Locale $locale, string $before): void
    {
        $email = $this->send($locale);
        $html = $email->getHtmlBody();

        $this->assertIsString($html);
        $this->assertStringContainsString($before . self::HOSTILE, (string) $email->getTextBody());
        $this->assertStringContainsString(
            $before . '&lt;a href=&quot;https://evil.test&quot;&gt;{contact}&lt;/a&gt;',
            $html,
        );
        $this->assertStringNotContainsString('<a ', $html);
    }

    /**
     * @return iterable<string, array{Locale, string}>
     */
    public static function provideAnArgumentIsEscapedInTheHtmlAndPlainInTheTextCases(): iterable
    {
        yield 'en' => [Locale::EN, 'Contact '];
        yield 'es' => [Locale::ES, 'Contacta con '];
    }

    public function testTheTextKeepsTheParagraphsApartAndTheHtmlPrintsTheEmphasisInBold(): void
    {
        $email = $this->send(Locale::ES);
        $html = $email->getHtmlBody();
        $paragraphs = \explode("\n\n", (string) $email->getTextBody());

        $this->assertCount(3, $paragraphs);
        $this->assertStringContainsString('de poco tiempo. Tu contraseña de ERPify ha cambiado.', $paragraphs[0]);
        $this->assertIsString($html);
        $this->assertStringContainsString('<html lang="es">', $html);
        $this->assertStringContainsString('y <strong>empieza por cerrar las demás sesiones</strong>;', $html);
        $this->assertSame(1, \substr_count($html, '<strong>'));
    }

    private function send(Locale $locale): Email
    {
        $mailer = new CapturingMailer();
        MailBench::notices($mailer)->send(
            new SecurityNotice(
                subject: new MailPhrase('account_locked.subject'),
                facts: [new MailPhrase('account_locked.fact'), new MailPhrase('password_changed.fact')],
                contact: new MailPhrase('account_locked.contact', ['contact' => self::HOSTILE]),
                guidance: new MailPhrase('account_locked.guidance'),
                emphasis: new MailPhrase('account_locked.emphasis'),
            ),
            'reader@erpify.test',
            $locale,
        );

        $email = $mailer->lastEmail;
        $this->assertInstanceOf(Email::class, $email);

        return $email;
    }
}
