<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Shared\ErrorContract\Application\ProblemLocaliser;
use Erpify\Shared\ErrorContract\Infrastructure\Http\ProblemDetailsFactory;
use Erpify\Shared\I18n\Domain\Locale;
use Erpify\Tests\Support\ApiSourceFiles;
use Erpify\Tests\Support\ProblemTypes;
use Erpify\Tests\Support\TranslationCoverageRules;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Yaml\Yaml;

/**
 * Every problem `type` the API mints has a title in every language but the one the code is written in, and no
 * catalogue holds a title nothing mints. At runtime a missing title is not visible as a defect: the problem is
 * answered in English, with a warning in the log. This is where it is one.
 *
 * What a green does not prove: that a translation says what its English says, nor that a title is true of every
 * failure that shares the type. It reads the types a `DomainException` and `ProblemDetailsFactory` mint, so a problem
 * body written anywhere else is outside it. The validation messages are {@see ValidationMessageCoverageGateTest}'s.
 *
 * @internal
 */
#[CoversNothing]
final class TranslationCoverageGateTest extends TestCase
{
    /** A floor, well under what the tree holds, so that a sweep that stopped reaching the classes cannot pass. */
    private const int MINIMUM_TYPES = 80;

    #[Test]
    #[DataProvider('provideEveryTypeHasExactlyOneTitleCases')]
    public function everyTypeHasExactlyOneTitle(Locale $locale): void
    {
        $types = ProblemTypes::ofTheApplication();
        $this->assertGreaterThanOrEqual(self::MINIMUM_TYPES, \count($types));

        // One from each place a type is minted: an exception, a marker, a status and the factory's own literals.
        foreach (['bank-in-use', 'conflict', 'http-error', 'validation-failed', 'unhandled-exception'] as $known) {
            $this->assertContains($known, $types);
        }

        $path = \sprintf(
            '%s/translations/%s+intl-icu.%s.yaml',
            \dirname(ApiSourceFiles::root()),
            ProblemLocaliser::DOMAIN,
            $locale->value,
        );
        $this->assertFileExists($path);
        $entries = Yaml::parseFile($path);
        $this->assertIsArray($entries);

        $violations = TranslationCoverageRules::violations($types, $entries);

        $this->assertSame([], $violations, $path . PHP_EOL . \implode(PHP_EOL, $violations));
    }

    /**
     * @return iterable<string, array{Locale}>
     */
    public static function provideEveryTypeHasExactlyOneTitleCases(): iterable
    {
        foreach (Locale::cases() as $locale) {
            if (Locale::source() !== $locale) {
                yield $locale->value => [$locale];
            }
        }
    }

    /**
     * @param array<array-key, mixed> $entries
     */
    #[Test]
    #[DataProvider('provideTheRulesRefuseADriftedCatalogueCases')]
    public function theRulesRefuseADriftedCatalogue(array $entries, string $expected): void
    {
        $violations = TranslationCoverageRules::violations(['gone', 'not-found'], $entries);

        $this->assertCount(1, $violations);
        $this->assertStringContainsString($expected, $violations[0]);
    }

    /**
     * @return iterable<string, array{array<array-key, mixed>, string}>
     */
    public static function provideTheRulesRefuseADriftedCatalogueCases(): iterable
    {
        yield 'a type with no title' => [['gone' => 'Ya no está.'], '"not-found" is minted and has no title'];
        yield 'an orphan title' => [
            ['gone' => 'Ya no está.', 'not-found' => 'No está.', 'lost' => 'Perdido.'],
            '"lost" has a title and nothing mints it',
        ];
        yield 'a blank title' => [['gone' => ' ', 'not-found' => 'No está.'], '"gone" has no sentence'];
        yield 'the key as its own title' => [['gone' => 'gone', 'not-found' => 'No está.'], '"gone" has no sentence'];
        yield 'a nested entry' => [['gone' => ['a' => 'b'], 'not-found' => 'No está.'], '"gone" has no sentence'];
        yield 'an argument' => [['gone' => 'Falta {id}.', 'not-found' => 'No está.'], '"gone" takes an argument'];
    }

    #[Test]
    public function aFaithfulCatalogueIsAccepted(): void
    {
        $this->assertSame([], TranslationCoverageRules::violations(['gone'], ['gone' => 'Ya no está.']));
    }

    #[Test]
    #[DataProvider('provideATypeThatCannotBeReadIsRefusedCases')]
    public function aTypeThatCannotBeReadIsRefused(string $body): void
    {
        $this->expectException(RuntimeException::class);

        ProblemTypes::ofDomainException(self::class, '<?php class Planted { ' . $body . ' }');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideATypeThatCannotBeReadIsRefusedCases(): iterable
    {
        yield 'none stated' => ['function a() { return new self(); }'];
        yield 'a variable' => ['function a() { return new self(type: $type); }'];
        yield 'a concatenation' => ["function a() { return new self(type: 'a-' . 'b', title: 'x'); }"];
        yield 'an unknown constant' => ['function a() { return new self(type: self::NOWHERE); }'];
        yield 'type() overridden' => ["function type(): string { return 'x'; }"];
    }

    #[Test]
    #[DataProvider('provideAFactoryTypeThatCannotBeReadIsRefusedCases')]
    public function aFactoryTypeThatCannotBeReadIsRefused(string $body): void
    {
        $this->expectException(RuntimeException::class);

        ProblemTypes::ofFactory(self::class, '<?php class Planted { ' . $body . ' }');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAFactoryTypeThatCannotBeReadIsRefusedCases(): iterable
    {
        yield 'an unknown constant' => ['function a() { new P(type: self::NOWHERE, title: 1); }'];
        yield 'an unknown variable' => ['function a() { new P(type: $t, title: 1); }'];
        yield 'a match, whose arms hold commas' => [
            "function a() { new P(type: match (true) { \$a => 'x', default => 'y' }, title: 1); }",
        ];
        yield 'a ternary' => ["function a() { new P(type: \$a ? 'x' : 'y'); }"];
        yield 'a fallback after a map that is not one of types' => [
            "function a() { new P(type: self::OTHER[\$a] ?? 'x'); }",
        ];
        yield 'a resolver returning something else' => [
            'function resolveDomainType() { return self::NOWHERE; }',
        ];
    }

    #[Test]
    public function aFactoryTypeIsReadToTheEndOfItsArgument(): void
    {
        $source = <<<'SOURCE'
            <?php class Planted {
                function a() {
                    new P(type: 'one', title: 1);
                    new P(type: self::UNHANDLED_TITLE_FALLBACK);
                    new P(type: self::HTTP_STATUS_TYPE_MAP[$e->status(1, 2)] ?? 'three', title: 1);
                    new P(type: $type);
                }
                function resolveDomainType() { return $explicitType; return 'four'; }
                function other() { return 'not-a-type'; }
            }
            SOURCE;

        $this->assertSame(
            ['one', 'An unexpected error occurred.', 'three', 'four'],
            ProblemTypes::ofFactory(ProblemDetailsFactory::class, $source),
        );
    }
}
