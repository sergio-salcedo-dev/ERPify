<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Mailer\Infrastructure;

use DateTimeImmutable;
use Erpify\Shared\I18n\Domain\Locale;
use Erpify\Shared\Mailer\Application\MailPhrase;
use Erpify\Shared\Mailer\Application\NotificationField;
use Erpify\Shared\Mailer\Infrastructure\BulletproofEmailChrome;
use Erpify\Shared\Mailer\Infrastructure\PlainTextNotificationMailer;
use Erpify\Shared\Mailer\Infrastructure\RedactingMailer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Email;

/**
 * @internal
 */
#[CoversClass(PlainTextNotificationMailer::class)]
#[CoversClass(NotificationField::class)]
final class PlainTextNotificationMailerTest extends TestCase
{
    #[DataProvider('provideTheMailIsWrittenInTheInstallationsLanguageCases')]
    public function testTheMailIsWrittenInTheInstallationsLanguage(Locale $locale, string $subject, string $body): void
    {
        $email = $this->send($locale, 'Acme', 'erpify.backoffice.bank.created');
        $html = $email->getHtmlBody();

        $this->assertSame($subject, $email->getSubject());
        // ICU sets a no-break space before the hour in some releases of its data.
        $this->assertSame($body, \preg_replace('/[\x{00a0}\x{202f}]/u', ' ', (string) $email->getTextBody()));
        $this->assertIsString($html);
        $this->assertStringContainsString('<html lang="' . $locale->value . '">', $html);
    }

    /**
     * @return iterable<string, array{Locale, string, string}>
     */
    public static function provideTheMailIsWrittenInTheInstallationsLanguageCases(): iterable
    {
        yield 'en' => [
            Locale::EN,
            '[ERPify] Bank created',
            "Event: erpify.backoffice.bank.created\n\nName: Acme\nCreated: March 8, 2017 at 2:22:37 PM GMT",
        ];
        yield 'es' => [
            Locale::ES,
            '[ERPify] Banco creado',
            "Evento: erpify.backoffice.bank.created\n\nNombre: Acme\nCreado: 8 de marzo de 2017, 14:22:37 GMT",
        ];
    }

    #[DataProvider('provideAValueIsPlainInTheTextAndEscapedInTheHtmlCases')]
    public function testAValueIsPlainInTheTextAndEscapedInTheHtml(Locale $locale): void
    {
        $email = $this->send($locale, '<img src=x onerror=alert(1)> & Co');
        $html = $email->getHtmlBody();

        $this->assertStringContainsString('<img src=x onerror=alert(1)> & Co', (string) $email->getTextBody());
        $this->assertIsString($html);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt; &amp; Co', $html);
        $this->assertStringNotContainsString('<img', $html);
    }

    /**
     * @return iterable<string, array{Locale}>
     */
    public static function provideAValueIsPlainInTheTextAndEscapedInTheHtmlCases(): iterable
    {
        foreach (Locale::cases() as $locale) {
            yield $locale->value => [$locale];
        }
    }

    public function testWithNoLabelTheFieldsAreTheWholeBody(): void
    {
        $this->assertStringStartsWith('Name: Acme', (string) $this->send(Locale::EN, 'Acme')->getTextBody());
    }

    private function send(Locale $installation, string $name, ?string $correlationLabel = null): Email
    {
        $mailer = new CapturingMailer();
        (new PlainTextNotificationMailer(
            new RedactingMailer($mailer),
            'noreply@erpify.test',
            new BulletproofEmailChrome(),
            MailBench::wording(),
            MailBench::locale(installation: $installation),
        ))->send(
            'ops@erpify.test',
            new MailPhrase('bank.created.subject'),
            [
                new NotificationField(new MailPhrase('bank.field.name'), $name),
                new NotificationField(
                    new MailPhrase('bank.field.created_at'),
                    new DateTimeImmutable('2017-03-08T14:22:37+00:00'),
                ),
            ],
            $correlationLabel,
        );

        $email = $mailer->lastEmail;
        $this->assertInstanceOf(Email::class, $email);

        return $email;
    }
}
