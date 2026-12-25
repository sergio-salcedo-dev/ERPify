<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Shared\I18n\Domain\Locale;
use Erpify\Shared\Mailer\Application\MailWording;
use Erpify\Tests\Support\ApiSourceFiles;
use Erpify\Tests\Support\MailCatalogueRules;
use Erpify\Tests\Support\MailPhraseSites;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Yaml\Yaml;

/**
 * Every phrase a mail names is in the mail catalogue of every language, with the arguments the code hands it, and no
 * catalogue holds a phrase nothing names. At runtime a missing phrase is not visible as a defect: the mail goes out
 * whole in English, with a warning in the log. This is where it is one.
 *
 * What a green does not prove: that a translation says what its English says, that the plural branches read well, nor
 * that a mail is worded from phrases at all — a sender writing a literal into a body is outside it. A subject is told
 * by its key, so one filed under another name is not held to taking no argument.
 *
 * @internal
 */
#[CoversNothing]
final class MailTranslationCoverageGateTest extends TestCase
{
    /** A floor, well under what the tree holds, so that a sweep that stopped reaching the senders cannot pass. */
    private const int MINIMUM_PHRASES = 50;

    #[Test]
    public function everyPhraseIsWordedInEveryLanguage(): void
    {
        $named = $this->phrasesOfTheApplication();
        $this->assertGreaterThanOrEqual(self::MINIMUM_PHRASES, \count($named));

        // One from each place a phrase is named: a notice, a link mail, the link scaffold and the bank's handler.
        $this->assertSame(['contact'], $named['account_locked.contact'] ?? null);
        $this->assertSame(['uses'], $named['second_step.recovery_code_used.fact'] ?? null);

        foreach (['invitation.subject', 'link.fallback', 'notification.event', 'bank.created.subject'] as $known) {
            $this->assertSame([], $named[$known] ?? null);
        }

        $catalogues = [];

        foreach (Locale::cases() as $locale) {
            $catalogues[$locale->value] = $this->flat($this->catalogue($locale));
        }

        $violations = MailCatalogueRules::violations($named, $catalogues);

        $this->assertSame([], $violations, \implode(PHP_EOL, $violations));
    }

    /**
     * @param array<string, mixed> $spanish what replaces or joins a faithful catalogue
     */
    #[Test]
    #[DataProvider('provideTheRulesRefuseADriftedCatalogueCases')]
    public function theRulesRefuseADriftedCatalogue(array $spanish, string ...$expected): void
    {
        [$named, $english, $faithful] = $this->planted();
        $violations = MailCatalogueRules::violations($named, [
            'en' => $english,
            'es' => \array_filter([...$faithful, ...$spanish], static fn (mixed $entry): bool => null !== $entry),
        ]);

        $this->assertSame($expected, $violations);
    }

    /**
     * @return iterable<string, array<int, array<string, mixed>|string>>
     */
    public static function provideTheRulesRefuseADriftedCatalogueCases(): iterable
    {
        yield 'a phrase with no entry' => [['a.fact' => null], 'es: "a.fact" is named by the code and has no entry.'];
        yield 'an orphan' => [['a.lost' => 'Perdido'], 'es: "a.lost" is named by nothing: remove the entry.'];
        yield 'a blank entry' => [['a.fact' => ' '], 'es: "a.fact" has no words.'];
        yield 'an entry that is a tree' => [['a.fact' => ['b' => 'c']], 'es: "a.fact" has no words.'];
        yield 'a pattern ICU refuses' => [['a.fact' => 'Un {roto'], 'es: "a.fact" is not a message ICU can read.'];
        yield 'an argument left out' => [
            ['a.contact' => 'Contacta ya.'],
            'es: "a.contact" takes [] and is given [contact].',
            'es: "a.contact" does not take the arguments of the original.',
        ];
        yield 'an argument renamed' => [
            ['a.contact' => 'Contacta con {contacto}.'],
            'es: "a.contact" takes [contacto] and is given [contact].',
            'es: "a.contact" does not take the arguments of the original.',
        ];
        yield 'an argument of another type' => [
            ['a.count' => 'Hay {uses}.'],
            'es: "a.count" does not take the arguments of the original.',
        ];
        yield 'a tag' => [['a.fact' => 'Ha <b>pasado</b>.'], 'es: "a.fact" holds markup: the template owns it.'];
        yield 'an entity' => [['a.fact' => 'Ha&nbsp;pasado.'], 'es: "a.fact" holds markup: the template owns it.'];
        yield 'an emphasis worded apart from its guidance' => [
            ['a.emphasis' => 'cierra antes'],
            'es: "a.emphasis" is not one part of the guidance beside it.',
        ];
        yield 'an entry left in English' => [['a.fact' => 'It happened.'], 'es: "a.fact" is not translated.'];
    }

    #[Test]
    public function aFaithfulCatalogueIsAcceptedAndASubjectWithAnArgumentIsNot(): void
    {
        [$named, $english, $spanish] = $this->planted();

        $this->assertSame([], MailCatalogueRules::violations($named, ['en' => $english, 'es' => $spanish]));
        $this->assertSame(
            ['en: "b.subject_several" is a subject and takes an argument.'],
            MailCatalogueRules::violations(['b.subject_several' => ['name']], ['en' => [
                'b.subject_several' => 'For {name}',
            ]]),
        );
    }

    #[Test]
    public function theSitesAreReadAcrossLinesAndNeverFromProse(): void
    {
        $source = <<<'SOURCE'
            <?php // new MailPhrase('comment')
            $a = "new MailPhrase('string')";
            $b = new MailPhrase('one');
            $c = new \Erpify\MailPhrase(
                'two',
                ['b' => $this->of([1, 2], ['x' => 1]), 'a' => 1],
            );
            SOURCE;

        $this->assertSame(['one' => [], 'two' => ['a', 'b']], MailPhraseSites::in($source));
    }

    #[Test]
    #[DataProvider('provideAPhraseThatCannotBeReadIsRefusedCases')]
    public function aPhraseThatCannotBeReadIsRefused(string $expression): void
    {
        $this->expectException(RuntimeException::class);

        MailPhraseSites::in('<?php ' . $expression . ';');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAPhraseThatCannotBeReadIsRefusedCases(): iterable
    {
        yield 'a variable' => ['new MailPhrase($key)'];
        yield 'a concatenation' => ["new MailPhrase('a.' . \$b)"];
        yield 'a constant' => ['new MailPhrase(self::KEY)'];
        yield 'arguments held elsewhere' => ["new MailPhrase('a', \$arguments)"];
        yield 'an argument with a name that is not a literal' => ["new MailPhrase('a', [\$name => 1])"];
        yield 'an argument with no name' => ["new MailPhrase('a', ['b'])"];
        yield 'one key given two sets of arguments' => ["[new MailPhrase('a'), new MailPhrase('a', ['b' => 1])]"];
    }

    /**
     * @return array<string, list<string>>
     */
    private function phrasesOfTheApplication(): array
    {
        $named = [];

        foreach (ApiSourceFiles::phpFiles() as $file) {
            $source = \file_get_contents((string) $file);
            $this->assertIsString($source);

            foreach (MailPhraseSites::in($source) as $key => $arguments) {
                $this->assertSame($named[$key] ?? $arguments, $arguments, $key . ' has two sets of arguments');
                $named[$key] = $arguments;
            }
        }

        return $named;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function catalogue(Locale $locale): array
    {
        $path = \sprintf(
            '%s/translations/%s+intl-icu.%s.yaml',
            \dirname(ApiSourceFiles::root()),
            MailWording::DOMAIN,
            $locale->value,
        );
        $this->assertFileExists($path);
        $entries = Yaml::parseFile($path);
        $this->assertIsArray($entries, $path);

        return $entries;
    }

    /**
     * @param array<array-key, mixed> $entries
     *
     * @return array<string, mixed>
     */
    private function flat(array $entries, string $prefix = ''): array
    {
        $flat = [];

        foreach ($entries as $key => $entry) {
            $flat = \is_array($entry)
                ? [...$flat, ...$this->flat($entry, $prefix . $key . '.')]
                : [...$flat, $prefix . $key => $entry];
        }

        return $flat;
    }

    /**
     * @return array{array<string, list<string>>, array<string, string>, array<string, string>}
     */
    private function planted(): array
    {
        return [
            ['a.fact' => [], 'a.contact' => ['contact'], 'a.count' => ['uses'], 'a.guidance' => [], 'a.emphasis' => []],
            [
                'a.fact' => 'It happened.',
                'a.contact' => 'Contact {contact}.',
                'a.count' => '{uses, plural, one {One was used.} other {# were used.}}',
                'a.guidance' => 'Sign out first, then rest.',
                'a.emphasis' => 'Sign out first',
            ],
            [
                'a.fact' => 'Ha pasado.',
                'a.contact' => 'Contacta con {contact}.',
                'a.count' => '{uses, plural, one {Se usó uno.} other {Se usaron #.}}',
                'a.guidance' => 'Cierra primero y después descansa.',
                'a.emphasis' => 'Cierra primero',
            ],
        ];
    }
}
