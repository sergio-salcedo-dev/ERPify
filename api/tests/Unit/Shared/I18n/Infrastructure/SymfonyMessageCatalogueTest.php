<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\I18n\Infrastructure;

use Erpify\Shared\I18n\Domain\Locale;
use Erpify\Shared\I18n\Infrastructure\SymfonyMessageCatalogue;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\Translator;

/**
 * @internal
 */
#[CoversClass(SymfonyMessageCatalogue::class)]
final class SymfonyMessageCatalogueTest extends TestCase
{
    private Translator $translator;

    protected function setUp(): void
    {
        $this->translator = new Translator('en');
        $this->translator->setFallbackLocales(['en']);
        $this->translator->addLoader('array', new ArrayLoader());
        $this->translator->addResource('array', ['gone' => 'Ya no está.'], 'es', 'problems');
        $this->translator->addResource('array', ['lost' => 'It is lost.'], 'en', 'problems');
    }

    public function testAMessageIsReadInTheLanguageNamedAndTheAmbientOneIsKept(): void
    {
        $message = (new SymfonyMessageCatalogue($this->translator))->find('problems', 'gone', Locale::ES);

        $this->assertSame('Ya no está.', $message);
        $this->assertSame('en', $this->translator->getLocale());
    }

    public function testTheArgumentsFillTheMessageAsTheyAre(): void
    {
        $message = '{n, plural, one {Un día} other {# días}} de {who}';
        $this->translator->addResource('array', ['due' => $message], 'es', 'mail+intl-icu');

        $this->assertSame(
            '3 días de <b>{n}</b>',
            (new SymfonyMessageCatalogue($this->translator))
                ->find('mail', 'due', Locale::ES, ['n' => 3, 'who' => '<b>{n}</b>']),
        );
    }

    public function testAnEntryOnlyTheFallbackHoldsIsAbsent(): void
    {
        $this->assertNull((new SymfonyMessageCatalogue($this->translator))->find('problems', 'lost', Locale::ES));
    }

    public function testAKeyNobodyHoldsIsAbsentAndNeverItself(): void
    {
        $this->assertNull((new SymfonyMessageCatalogue($this->translator))->find('problems', 'nowhere', Locale::ES));
        $this->assertNull((new SymfonyMessageCatalogue($this->translator))->find('elsewhere', 'gone', Locale::ES));
    }

    #[DataProvider('provideTheCountPicksTheFormAndTheArgumentsFillItCases')]
    public function testTheCountPicksTheFormAndTheArgumentsFillIt(int $count, string $expected): void
    {
        $this->translator->addResource('array', ['rows' => 'Hay {{ n }} fila.|Hay {{ n }} filas.'], 'es', 'problems');

        $message = (new SymfonyMessageCatalogue($this->translator))
            ->find('problems', 'rows', Locale::ES, ['{{ n }}' => (string) $count], $count)
        ;

        $this->assertSame($expected, $message);
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function provideTheCountPicksTheFormAndTheArgumentsFillItCases(): iterable
    {
        yield 'none' => [0, 'Hay 0 filas.'];
        yield 'one' => [1, 'Hay 1 fila.'];
        yield 'several' => [2, 'Hay 2 filas.'];
    }

    public function testAnArgumentIsWrittenAsItIsAndNeverRead(): void
    {
        $this->translator->addResource('array', ['owner' => 'Es de {{ who }}.'], 'es', 'problems');

        $message = (new SymfonyMessageCatalogue($this->translator))
            ->find('problems', 'owner', Locale::ES, ['{{ who }}' => '{count, plural} | %count%'])
        ;

        $this->assertSame('Es de {count, plural} | %count%.', $message);
    }
}
