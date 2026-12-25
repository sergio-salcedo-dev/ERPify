<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Shared\I18n\Domain\Locale;
use Erpify\Shared\Validation\Infrastructure\PasswordPolicy;
use Erpify\Tests\Support\ConstraintMessages;
use Erpify\Tests\Support\ConstraintTranslations;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Every sentence a validation failure is written from has a translation in every language but the one the code is
 * written in, ours or the one the validator ships, and no entry of ours is an orphan. At runtime a missing one is not
 * visible as a defect: the whole problem is answered in English, with a warning in the log. This is where it is one.
 *
 * What a green does not prove: that a translation says what its English says. It reads the places
 * {@see ConstraintMessages} names, so a sentence a vendor class builds by hand, or the untouched default of a
 * constraint nested in an attribute, is outside it.
 *
 * @internal
 */
#[CoversNothing]
final class ValidationMessageCoverageGateTest extends TestCase
{
    /** A floor, so that a collector that stops reading cannot pass by finding nothing. */
    private const int MINIMUM_MESSAGES = 60;

    /** In order: an attribute, a constraint's own type, a violation built by hand twice, a body, the framework. */
    private const array ONE_MESSAGE_FROM_EACH_PLACE = [
        'The name field is required.',
        PasswordPolicy::TOO_SHORT_MESSAGE,
        'Choose at least one preference.',
        'This field is not part of this request.',
        'The password must not be empty.',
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

    #[Test]
    #[DataProvider('provideAMessageThatCannotBeReadIsRefusedCases')]
    public function aMessageThatCannotBeReadIsRefused(string $body): void
    {
        $this->expectException(RuntimeException::class);

        ConstraintMessages::writtenIn(self::class, self::planted($body));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAMessageThatCannotBeReadIsRefusedCases(): iterable
    {
        yield 'a violation from a variable' => ['$context->buildViolation($message)->addViolation();'];
        yield 'a concatenation' => ["\$context->buildViolation('a ' . 'b')->addViolation();"];
        yield 'a constraint given a call' => ['new Assert\NotBlank(message: \sprintf($a, $b));'];
        yield 'a violation built by hand' => ['new ConstraintViolation($message, null, [], null, null, null);'];
        yield 'an unknown constant' => ['$context->buildViolation(self::NOWHERE)->addViolation();'];
    }

    #[Test]
    public function everyMessageASourceWritesIsRead(): void
    {
        $source = self::planted(<<<'BODY'
            $context->buildViolation("It's one.")->addViolation();
            new Assert\All([new Assert\Choice(callback: [1, 2], multipleMessage: 'Two.', max: 3)]);
            new ConstraintViolation('Three.', 'Three.', [], null, null, null);
            new ConstraintViolation(message: $violation->getMessage(), messageTemplate: 'Four.');
            new ProblemViolation(message: $hint);
            BODY);

        $messages = ConstraintMessages::writtenIn(self::class, $source);

        $this->assertSame(["It's one.", 'Two.', 'Three.', 'Four.'], \array_values(\array_intersect(
            $messages,
            ["It's one.", 'Two.', 'Three.', 'Four.'],
        )));
        // The defaults of a constraint built in a body are what it says when nothing replaces them.
        $this->assertContains('The value you selected is not a valid choice.', $messages);
    }

    private static function planted(string $body): string
    {
        return '<?php use Symfony\Component\Validator\Constraints as Assert; class Planted { function a() { '
            . $body . ' } }';
    }
}
