<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Mailer\Application;

use Erpify\Shared\I18n\Domain\Locale;
use Erpify\Shared\Mailer\Application\MailLocale;
use Erpify\Tests\Double\I18n\FixedRecipientLocale;
use Erpify\Tests\Unit\Iam\Identity\Application\RecordingLogger;
use Erpify\Tests\Unit\Shared\Images\Infrastructure\ThrowingLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

/**
 * @internal
 */
#[CoversClass(MailLocale::class)]
final class MailLocaleTest extends TestCase
{
    private const string PERSON = '0190b0d2-7a51-7a30-9d1c-0f4f5a6b7c8d';

    #[DataProvider('provideTheChosenLanguageWinsOverTheInstallationsCases')]
    public function testTheChosenLanguageWinsOverTheInstallations(Locale $chosen, string $installation): void
    {
        $locale = new MailLocale(new FixedRecipientLocale($chosen), new NullLogger(), $installation);

        $this->assertSame($chosen, $locale->forPerson(self::PERSON));
    }

    /**
     * @return iterable<string, array{Locale, string}>
     */
    public static function provideTheChosenLanguageWinsOverTheInstallationsCases(): iterable
    {
        yield 'Spanish where the installation is English' => [Locale::ES, 'en'];
        yield 'English where the installation is Spanish' => [Locale::EN, 'es'];
    }

    #[DataProvider('provideAPersonWhoChoseNoneAndAMailboxWithNoAccountGetTheInstallationsCases')]
    public function testAPersonWhoChoseNoneAndAMailboxWithNoAccountGetTheInstallations(
        string $installation,
        Locale $expected,
    ): void {
        $languages = new FixedRecipientLocale();
        $locale = new MailLocale($languages, new NullLogger(), $installation);

        $this->assertSame($expected, $locale->forInstallation());
        $this->assertSame([], $languages->askedAbout, 'nobody is looked up for a mailbox that is nobody');
        $this->assertSame($expected, $locale->forPerson(self::PERSON));
    }

    /**
     * @return iterable<string, array{string, Locale}>
     */
    public static function provideAPersonWhoChoseNoneAndAMailboxWithNoAccountGetTheInstallationsCases(): iterable
    {
        yield 'Spanish' => ['es', Locale::ES];
        yield 'English' => ['en', Locale::EN];
        yield 'unset' => ['', Locale::ES];
        yield 'one the application does not speak' => ['fr', Locale::ES];
    }

    public function testALookupThatFailsCostsTheLanguageAndLogsNobody(): void
    {
        $logger = new RecordingLogger();
        $failure = new RuntimeException('invalid input syntax for type uuid: "' . self::PERSON . '"');
        $locale = new MailLocale(new FixedRecipientLocale(failure: $failure), $logger, 'en');

        $this->assertSame(Locale::EN, $locale->forPerson(self::PERSON));
        $this->assertCount(1, $logger->records);
        $this->assertSame(['exception_class' => RuntimeException::class], $logger->records[0]['context']);
        $this->assertStringNotContainsString(self::PERSON, \json_encode($logger->records, JSON_THROW_ON_ERROR));
    }

    public function testALogThatCannotBeWrittenDoesNotStopTheMailEither(): void
    {
        $failing = new FixedRecipientLocale(failure: new RuntimeException('store down'));

        $this->assertSame(Locale::ES, (new MailLocale($failing, new ThrowingLogger(), 'es'))->forPerson(self::PERSON));
    }
}
