<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\ErrorContract\Infrastructure\Http;

use Erpify\Shared\ErrorContract\Application\ProblemViolation;
use Erpify\Shared\ErrorContract\Infrastructure\Http\ViolationProjection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionClassConstant;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\RequestPayloadValueResolver;
use Symfony\Component\Serializer\Normalizer\BackedEnumNormalizer;
use Symfony\Component\Validator\ConstraintViolation;

/**
 * @internal
 */
#[CoversClass(ViolationProjection::class)]
#[CoversClass(ProblemViolation::class)]
final class ViolationProjectionTest extends TestCase
{
    private const string UNINFORMATIVE = 'This value was of an unexpected type.';

    public function testAnEntryKeepsOnlyTheParametersItsSentenceNames(): void
    {
        $entry = $this->entryOf(new ConstraintViolation(
            message: 'At most 50.',
            messageTemplate: 'At most {{ limit }}.',
            parameters: ['{{ limit }}' => 50, '{{ value }}' => 'ES9121000418450200051332'],
            root: null,
            propertyPath: 'code',
            invalidValue: 'ES9121000418450200051332',
            plural: 50,
            code: 'c',
        ));

        $this->assertSame([
            'field' => 'code',
            'message' => 'At most 50.',
            'code' => 'c',
            'template' => 'At most {{ limit }}.',
            'arguments' => ['{{ limit }}' => '50'],
            'count' => 50,
        ], \get_object_vars($entry));
        $this->assertSame('{"field":"code","message":"At most 50.","code":"c"}', \json_encode($entry));
    }

    public function testAParameterThatIsNotTextIsLeftOut(): void
    {
        $entry = $this->entryOf(new ConstraintViolation(
            message: 'x',
            messageTemplate: '{{ a }} {{ b }}',
            parameters: ['{{ a }}' => ['array'], '{{ b }}' => null, 3 => 'list', '' => 'empty'],
            root: null,
            propertyPath: 'f',
            invalidValue: null,
        ));

        $this->assertSame([], $entry->arguments);
    }

    public function testTheEnumHintIsSplitSoThatItsValuesCanBeSaidInAnotherLanguage(): void
    {
        $hint = 'The data must be one of the following values: "detailed", "light"';

        $entry = $this->entryOf($this->unexpectedType($hint));

        $this->assertSame($hint, $entry->message);
        $this->assertSame('The data must be one of the following values: {{ choices }}', $entry->template);
        $this->assertSame(['{{ choices }}' => '"detailed", "light"'], $entry->arguments);
    }

    #[DataProvider('provideAHintIsUsedOnlyWhenItIsSafeAndSaysMoreCases')]
    public function testAHintIsUsedOnlyWhenItIsSafeAndSaysMore(
        string $template,
        mixed $hint,
        string $expectedMessage,
        string $expectedTemplate,
    ): void {
        $entry = $this->entryOf($this->unexpectedType($hint, $template));

        $this->assertSame($expectedMessage, $entry->message);
        $this->assertSame($expectedTemplate, $entry->template);
    }

    /**
     * @return iterable<string, array{string, mixed, string, string}>
     */
    public static function provideAHintIsUsedOnlyWhenItIsSafeAndSaysMoreCases(): iterable
    {
        yield 'another sentence, looked up by its own words' => [
            self::UNINFORMATIVE, 'It must be a colour.', 'It must be a colour.', 'It must be a colour.',
        ];
        yield 'one naming a class' => [
            self::UNINFORMATIVE, 'The class Erpify\Foo is missing.', self::UNINFORMATIVE, self::UNINFORMATIVE,
        ];
        yield 'an enum hint naming a class' => [
            self::UNINFORMATIVE,
            'The data must be one of the following values: "Erpify\Foo"',
            self::UNINFORMATIVE,
            self::UNINFORMATIVE,
        ];
        yield 'an empty one' => [self::UNINFORMATIVE, '', self::UNINFORMATIVE, self::UNINFORMATIVE];
        yield 'one that is not text' => [self::UNINFORMATIVE, 3, self::UNINFORMATIVE, self::UNINFORMATIVE];
        yield 'beside a sentence that already says something' => [
            'This value should be of type int.',
            'The data must be one of the following values: 1, 2',
            'This value should be of type int.',
            'This value should be of type int.',
        ];
    }

    /**
     * Both literals belong to the framework: rephrased upstream, the hint would stop being used, or would send the
     * whole answer back to English, with nothing else to say so.
     */
    public function testTheFrameworkStillWritesTheSentencesThisReads(): void
    {
        $producers = [
            'UNINFORMATIVE_TEMPLATE' => RequestPayloadValueResolver::class,
            'ENUM_HINT_OPENING' => BackedEnumNormalizer::class,
        ];

        foreach ($producers as $constant => $producer) {
            $literal = (new ReflectionClassConstant(ViolationProjection::class, $constant))->getValue();
            $this->assertIsString($literal);
            $this->assertStringContainsString(
                "'" . $literal . "'",
                (string) \file_get_contents((string) (new ReflectionClass($producer))->getFileName()),
            );
        }
    }

    private function unexpectedType(mixed $hint, string $template = self::UNINFORMATIVE): ConstraintViolation
    {
        return new ConstraintViolation(
            message: $template,
            messageTemplate: $template,
            parameters: ['hint' => $hint],
            root: null,
            propertyPath: 'mode',
            invalidValue: 'other',
        );
    }

    private function entryOf(ConstraintViolation $violation): ProblemViolation
    {
        $entries = ViolationProjection::of([$violation]);
        $this->assertCount(1, $entries);

        return $entries[0];
    }
}
