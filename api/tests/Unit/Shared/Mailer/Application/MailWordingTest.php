<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Mailer\Application;

use Erpify\Shared\I18n\Application\MessageCatalogue;
use Erpify\Shared\I18n\Domain\Locale;
use Erpify\Shared\I18n\Infrastructure\SymfonyMessageCatalogue;
use Erpify\Shared\Mailer\Application\MailCannotBeWorded;
use Erpify\Shared\Mailer\Application\MailPhrase;
use Erpify\Shared\Mailer\Application\MailWording;
use Erpify\Shared\Mailer\Application\WordedMail;
use Erpify\Tests\Double\I18n\InMemoryMessageCatalogue;
use Erpify\Tests\Unit\Iam\Identity\Application\RecordingLogger;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;

/**
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the wording, a real translator and a log
 */
#[CoversClass(MailWording::class)]
#[CoversClass(WordedMail::class)]
#[CoversClass(MailPhrase::class)]
#[CoversClass(MailCannotBeWorded::class)]
final class MailWordingTest extends TestCase
{
    public function testEveryPhraseIsWordedInTheLanguageAskedForWithItsArguments(): void
    {
        $mail = (new MailWording($this->catalogue(), new NullLogger()))->word($this->phrases(), Locale::ES);

        $this->assertSame(Locale::ES, $mail->locale);
        $this->assertSame('Asunto', $mail->text('subject'));
        $this->assertSame('Contacta con <a@b.test>.', $mail->text('contact'), "plain: escaping is the template's");
        $this->assertTrue($mail->has('contact'));
        $this->assertFalse($mail->has('guidance'));
    }

    /** The mail names the language it is in, not the one it was asked for in. */
    public function testAMailMissingOnePhraseGoesOutWholeInTheSourceLanguage(): void
    {
        $logger = new RecordingLogger();
        $phrases = $this->phrases() + ['only' => new MailPhrase('only_english')];

        $mail = (new MailWording($this->catalogue(), $logger))->word($phrases, Locale::ES);

        $this->assertSame(Locale::EN, $mail->locale);
        $this->assertSame('Subject', $mail->text('subject'));
        $this->assertCount(1, $logger->records);
        $this->assertSame(
            ['key' => 'only_english', 'locale' => 'es', 'failure_class' => null],
            $logger->records[0]['context'],
        );
        $this->assertStringNotContainsString('a@b.test', \json_encode($logger->records, JSON_THROW_ON_ERROR));
    }

    /** A malformed ICU message throws from the formatter, and costs the language alone. */
    public function testAPhraseThatCannotBeFormattedFallsBackToo(): void
    {
        $logger = new RecordingLogger();
        $phrases = ['subject' => new MailPhrase('broken_spanish')];

        $mail = (new MailWording($this->catalogue(), $logger))->word($phrases, Locale::ES);

        $this->assertSame('Fine', $mail->text('subject'));
        $this->assertNotNull($logger->records[0]['context']['failure_class'] ?? null);
    }

    /** The source language is the first to be tried, not the last. */
    public function testAMailTheSourceLanguageCannotWordGoesOutInTheOther(): void
    {
        $logger = new RecordingLogger();
        $phrases = $this->phrases() + ['only' => new MailPhrase('only_spanish')];

        $mail = (new MailWording($this->catalogue(), $logger))->word($phrases, Locale::EN);

        $this->assertSame(Locale::ES, $mail->locale);
        $this->assertSame('Asunto', $mail->text('subject'));
        $this->assertCount(1, $logger->records);
    }

    public function testACatalogueThatCannotBeReadInAnyLanguageIsAFaultAndNotABlankMail(): void
    {
        $wording = new MailWording(
            new InMemoryMessageCatalogue(failure: new RuntimeException('unreadable')),
            new NullLogger(),
        );

        $this->expectException(MailCannotBeWorded::class);
        $this->expectExceptionMessageIsOrContains('cannot word this mail in any language');

        $wording->word($this->phrases(), Locale::ES);
    }

    public function testAPartTheSenderNeverNamedIsADefect(): void
    {
        $this->expectException(LogicException::class);

        (new WordedMail(Locale::EN, []))->text('subject');
    }

    /**
     * @return array<string, MailPhrase>
     */
    private function phrases(): array
    {
        return [
            'subject' => new MailPhrase('subject'),
            'contact' => new MailPhrase('contact', ['contact' => '<a@b.test>']),
        ];
    }

    private function catalogue(): MessageCatalogue
    {
        $domain = MailWording::DOMAIN . '+intl-icu';
        $translator = new Translator('en');
        $translator->setFallbackLocales(['en']);
        $translator->addLoader('array', new ArrayLoader());
        $translator->addResource('array', [
            'subject' => 'Subject',
            'contact' => 'Contact {contact}.',
            'only_english' => 'Only here',
            'broken_spanish' => 'Fine',
        ], 'en', $domain);
        $translator->addResource('array', [
            'subject' => 'Asunto',
            'contact' => 'Contacta con {contact}.',
            'only_spanish' => 'Solo aquí',
            'broken_spanish' => 'Roto {uses, plural, one {uno}',
        ], 'es', $domain);

        return new SymfonyMessageCatalogue($translator);
    }
}
