<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Mailer\Infrastructure;

use DateTimeImmutable;
use DateTimeInterface;
use Erpify\Shared\I18n\Domain\Locale;
use Erpify\Shared\Mailer\Application\MailPhrase;
use Erpify\Shared\Mailer\Application\NotificationField;
use Erpify\Shared\Mailer\Application\NotificationRecipient;
use Erpify\Shared\Mailer\Infrastructure\PlainTextNotificationMailer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Email;

/**
 * @internal
 */
#[CoversClass(PlainTextNotificationMailer::class)]
#[CoversClass(NotificationField::class)]
#[CoversClass(NotificationRecipient::class)]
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
            "Event: erpify.backoffice.bank.created\n\nName: Acme\nCreated: 8 March 2017 at 14:22:37 GMT",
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

    /** ICU knows neither `Z` nor an offset past its range, and PHP reads both. */
    #[DataProvider('provideADateIcuRefusesDoesNotLoseTheMailCases')]
    public function testADateIcuRefusesDoesNotLoseTheMail(Locale $locale, string $date, string $written): void
    {
        $text = (string) $this->send($locale, 'Acme', date: $date)->getTextBody();

        $this->assertStringContainsString($written, (string) \preg_replace('/[\x{00a0}\x{202f}]/u', ' ', $text));
    }

    /**
     * @return iterable<string, array{Locale, string, string}>
     */
    public static function provideADateIcuRefusesDoesNotLoseTheMailCases(): iterable
    {
        yield 'Z is UTC, en' => [Locale::EN, '2017-03-08T14:22:37Z', 'Created: 8 March 2017 at 14:22:37 GMT'];
        yield 'Z is UTC, es' => [Locale::ES, '2017-03-08T14:22:37Z', 'Creado: 8 de marzo de 2017, 14:22:37 GMT'];
        yield 'a named zone is its offset, en' => [
            Locale::EN, '2017-03-08T14:22:37CEST', 'Created: 8 March 2017 at 14:22:37 GMT+2',
        ];
        yield 'a named zone is its offset, es' => [
            Locale::ES, '2017-03-08T14:22:37CEST', 'Creado: 8 de marzo de 2017, 14:22:37 GMT+2',
        ];
        yield 'an offset nobody has, en' => [
            Locale::EN, '2017-03-08T14:22:37+99:00', 'Created: 2017-03-08T14:22:37+99:00',
        ];
        yield 'an offset nobody has, es' => [
            Locale::ES, '2017-03-08T14:22:37+99:00', 'Creado: 2017-03-08T14:22:37+99:00',
        ];
    }

    public function testWithNoLabelTheFieldsAreTheWholeBody(): void
    {
        $this->assertStringStartsWith('Name: Acme', (string) $this->send(Locale::EN, 'Acme')->getTextBody());
    }

    private function send(
        Locale $installation,
        string $name,
        ?string $correlationLabel = null,
        string $date = '2017-03-08T14:22:37+00:00',
    ): Email {
        // As the event's reader parses it: the constructor refuses an offset this format admits.
        $instant = DateTimeImmutable::createFromFormat(DateTimeInterface::ATOM, $date);
        $this->assertInstanceOf(DateTimeImmutable::class, $instant);
        $mailer = new CapturingMailer();
        MailBench::notifications($mailer, $installation)->send(
            new NotificationRecipient('0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4b01', 'administrator@erpify.test'),
            new MailPhrase('bank.created.subject'),
            [
                new NotificationField(new MailPhrase('bank.field.name'), $name),
                new NotificationField(
                    new MailPhrase('bank.field.created_at'),
                    $instant,
                ),
            ],
            $correlationLabel,
        );

        $email = $mailer->lastEmail;
        $this->assertInstanceOf(Email::class, $email);

        return $email;
    }
}
