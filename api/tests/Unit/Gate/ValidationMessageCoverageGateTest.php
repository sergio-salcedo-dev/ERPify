<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Shared\I18n\Domain\Locale;
use Erpify\Shared\Validation\Infrastructure\PasswordPolicy;
use Erpify\Tests\Support\ConstraintMessages;
use Erpify\Tests\Support\ConstraintTranslations;
use Erpify\Tests\Support\RepositoryRoot;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Every sentence a validation failure is written from has a translation in every language but the one the code is
 * written in, ours or the one the validator ships, and no entry of ours is an orphan. At runtime a missing one is not
 * visible as a defect: the whole problem is answered in English, with a warning in the log. This is where it is one.
 *
 * What a green does not prove: that a translation says what its English says, or that a sentence was written where
 * nothing looks. {@see ConstraintMessages} lists the places it reads and those it does not see.
 *
 * @internal
 */
#[CoversNothing]
final class ValidationMessageCoverageGateTest extends TestCase
{
    /** A floor, so that a collector that stops reading cannot pass by finding nothing. */
    private const int MINIMUM_MESSAGES = 60;

    /** In order: an attribute, a constraint's own type, two violations by hand, a body, a denormalizer, the framework. */
    private const array ONE_MESSAGE_FROM_EACH_PLACE = [
        'The name field is required.',
        PasswordPolicy::TOO_SHORT_MESSAGE,
        'Choose at least one preference.',
        'This field is not part of this request.',
        'The password must not be empty.',
        'Send this file as an upload; a request body cannot describe one.',
        'This value should be of type {{ type }}.',
    ];

    #[Test]
    #[DataProvider('provideEveryValidationMessageHasATranslationCases')]
    public function everyValidationMessageHasATranslation(Locale $locale): void
    {
        $messages = ConstraintMessages::ofTheApplication();
        $this->assertGreaterThanOrEqual(self::MINIMUM_MESSAGES, \count($messages));

        foreach (self::ONE_MESSAGE_FROM_EACH_PLACE as $known) {
            $this->assertContains($known, $messages);
        }

        $violations = ConstraintTranslations::violations(
            $messages,
            ConstraintTranslations::ofTheApplication($locale),
            ConstraintTranslations::ofTheValidator($locale),
        );

        $this->assertSame(
            [],
            $violations,
            ConstraintTranslations::pathOf($locale) . PHP_EOL . \implode(PHP_EOL, $violations),
        );
    }

    /**
     * @return iterable<string, array{Locale}>
     */
    public static function provideEveryValidationMessageHasATranslationCases(): iterable
    {
        foreach (Locale::cases() as $locale) {
            if (Locale::source() !== $locale) {
                yield $locale->value => [$locale];
            }
        }
    }

    /**
     * @param array<array-key, mixed> $own
     */
    #[Test]
    #[DataProvider('provideTheRulesRefuseADriftedValidationCatalogueCases')]
    public function theRulesRefuseADriftedValidationCatalogue(array $own, string $expected): void
    {
        $violations = ConstraintTranslations::violations(
            ['The name must not exceed {{ limit }}.', 'One.|Many.', 'Blank.'],
            $own + ['One.|Many.' => 'Uno.|Varios.'],
            ['Blank.' => 'Vacío.', 'Nobody says this.' => 'Nadie dice esto.'],
        );

        $this->assertCount(1, $violations);
        $this->assertStringContainsString($expected, $violations[0]);
    }

    /**
     * @return iterable<string, array{array<array-key, mixed>, string}>
     */
    public static function provideTheRulesRefuseADriftedValidationCatalogueCases(): iterable
    {
        $name = 'The name must not exceed {{ limit }}.';
        $good = [$name => 'El nombre no puede superar {{ limit }}.'];

        yield 'a message with no translation' => [[], 'has no translation'];
        yield 'an orphan' => [$good + ['Gone.' => 'Ya no está.'], '"Gone." has a translation and nothing says it'];
        yield 'a blank entry' => [[$name => ' '], 'is not translated'];
        yield 'the English as its own translation' => [[$name => $name], 'is not translated'];
        yield 'a nested entry' => [[$name => ['a' => 'b']], 'is not translated'];
        yield 'a lost placeholder' => [[$name => 'El nombre es demasiado largo.'], 'the same placeholders'];
        yield 'the refused value' => [[$name => '«{{ value }}» supera {{ limit }}.'], 'the same placeholders'];
        yield 'a lost plural' => [$good + ['One.|Many.' => 'Varios.'], 'the same singular and plural'];
        yield 'a reworded vendor entry that is empty' => [$good + ['Blank.' => ''], 'is not translated'];
    }

    #[Test]
    public function aFaithfulValidationCatalogueIsAccepted(): void
    {
        $this->assertSame([], ConstraintTranslations::violations(
            ['Blank.', 'One {{ limit }}.|Many {{ limit }}.'],
            ['One {{ limit }}.|Many {{ limit }}.' => 'Uno {{ limit }}.|Varios {{ limit }}.'],
            ['Blank.' => 'Vacío.'],
        ));
    }

    /**
     * The application's own forms refuse some rules before the API does. Where both say the same English, a reader
     * who meets the rule on either side reads one sentence.
     */
    #[Test]
    public function theClientSaysTheSameRuleInTheSameWords(): void
    {
        $spanish = ConstraintTranslations::ofTheApplication(Locale::ES);
        $shared = 0;

        foreach (\glob(RepositoryRoot::path() . '/pwa/messages/en/*.json') ?: [] as $file) {
            $translated = self::sentencesOf(\str_replace('/en/', '/es/', $file));

            foreach (self::sentencesOf($file) as $key => $english) {
                if (\is_string($english) && \array_key_exists($english, $spanish)) {
                    ++$shared;
                    $this->assertSame($spanish[$english], $translated[$key] ?? null, \basename($file) . ' ' . $key);
                }
            }
        }

        $this->assertGreaterThan(0, $shared);
    }

    /**
     * @return array<string, mixed> by the path of the key
     */
    private static function sentencesOf(string $file): array
    {
        $catalogue = \json_decode((string) \file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);

        return self::flattened((array) $catalogue, '');
    }

    /**
     * @param array<array-key, mixed> $branch
     *
     * @return array<string, mixed>
     */
    private static function flattened(array $branch, string $path): array
    {
        $leaves = [];

        foreach ($branch as $key => $value) {
            $leaves += \is_array($value) ? self::flattened($value, $path . $key . '.') : [$path . $key => $value];
        }

        return $leaves;
    }
}
