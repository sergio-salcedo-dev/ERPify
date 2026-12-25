<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\ErrorContract\Application;

use Erpify\Shared\ErrorContract\Application\ProblemDetails;
use Erpify\Shared\ErrorContract\Application\ProblemLocaliser;
use Erpify\Shared\ErrorContract\Application\ProblemViolation;
use Erpify\Shared\I18n\Domain\Locale;
use Erpify\Tests\Double\I18n\InMemoryMessageCatalogue;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\ErrorHandler\BufferingLogger;

/**
 * @internal
 */
#[CoversClass(ProblemLocaliser::class)]
final class ProblemLocaliserTest extends TestCase
{
    private const string SPANISH = 'No se ha encontrado el banco.';

    public function testOnlyTheTitleChanges(): void
    {
        $problem = $this->problem();
        $logger = new BufferingLogger();

        $localised = (new ProblemLocaliser(new InMemoryMessageCatalogue(['bank-not-found' => self::SPANISH]), $logger))
            ->localise($problem, Locale::ES)
        ;

        $this->assertSame(Locale::ES, $localised->language);
        $this->assertSame(
            \array_replace($problem->toArray(), ['title' => self::SPANISH]),
            $localised->problem->toArray(),
        );
        $this->assertSame([], $logger->cleanLogs());
    }

    public function testTheSourceLanguageNeverReachesTheCatalogue(): void
    {
        $problem = $this->problem();
        $messages = new InMemoryMessageCatalogue(failure: new RuntimeException('The catalogue was read.'));
        $logger = new BufferingLogger();

        $localised = (new ProblemLocaliser($messages, $logger))->localise($problem, Locale::EN);

        $this->assertSame($problem, $localised->problem);
        $this->assertSame(Locale::EN, $localised->language);
        $this->assertSame([], $logger->cleanLogs());
    }

    public function testATypeWithNoTitleIsAnsweredInEnglishAndSaidSo(): void
    {
        $problem = $this->problem();
        $logger = new BufferingLogger();

        $localised = (new ProblemLocaliser(new InMemoryMessageCatalogue(), $logger))->localise($problem, Locale::ES);

        $this->assertSame($problem, $localised->problem);
        $this->assertSame(Locale::EN, $localised->language);
        $this->assertSame([[
            'warning',
            'Problem title not available in the requested language.',
            ['type' => 'bank-not-found', 'locale' => 'es', 'failure_class' => null],
        ]], $logger->cleanLogs());
    }

    public function testACatalogueThatFailsCostsTheTranslationAndNotTheAnswer(): void
    {
        $problem = $this->problem();
        $logger = new BufferingLogger();
        $messages = new InMemoryMessageCatalogue(failure: new RuntimeException('Broken pattern.'));

        $localised = (new ProblemLocaliser($messages, $logger))->localise($problem, Locale::ES);

        $this->assertSame($problem, $localised->problem);
        $this->assertSame(Locale::EN, $localised->language);
        $this->assertSame(
            ['type' => 'bank-not-found', 'locale' => 'es', 'failure_class' => RuntimeException::class],
            $this->contextOfTheOnlyRecord($logger),
        );
    }

    public function testALoggerThatFailsCostsTheWarningAndNotTheAnswer(): void
    {
        $problem = $this->problem();
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('warning')->willThrowException(new RuntimeException('The log is unreachable.'));

        $localised = (new ProblemLocaliser(new InMemoryMessageCatalogue([]), $logger))->localise($problem, Locale::ES);

        $this->assertSame($problem, $localised->problem);
        $this->assertSame(Locale::EN, $localised->language);
    }

    /**
     * No producer writes a `detail`. One that did would have no translation, and a body in two languages has no
     * truthful `Content-Language`.
     */
    public function testAProblemWithADetailIsAnsweredWholeInEnglish(): void
    {
        $problem = $this->problem('Two accounts still use it.');
        $messages = new InMemoryMessageCatalogue(['bank-not-found' => self::SPANISH]);

        $localised = (new ProblemLocaliser($messages, new BufferingLogger()))->localise($problem, Locale::ES);

        $this->assertSame($problem, $localised->problem);
        $this->assertSame(Locale::EN, $localised->language);
    }

    public function testEveryViolationIsWordedAndKeepsWhatAMachineReads(): void
    {
        $problem = $this->refusal(
            new ProblemViolation('name', 'It is blank.', 'c1', 'It is blank.'),
            new ProblemViolation('code', 'At most 50.', 'c2', 'At most {{ limit }}.', ['{{ limit }}' => '50'], 50),
        );
        $logger = new BufferingLogger();

        $localised = $this->localiserOf([
            'It is blank.' => 'Está vacío.',
            'At most {{ limit }}.' => 'Como máximo {{ limit }}.',
        ], $logger)->localise($problem, Locale::ES);

        $this->assertSame(Locale::ES, $localised->language);
        $this->assertSame(
            [
                ['field' => 'name', 'message' => 'Está vacío.', 'code' => 'c1'],
                ['field' => 'code', 'message' => 'Como máximo 50.', 'code' => 'c2'],
            ],
            \json_decode((string) \json_encode($localised->problem->violations()), true),
        );
        $this->assertSame(\array_keys($problem->toArray()), \array_keys($localised->problem->toArray()));
        $this->assertSame(['x'], $localised->problem->extensions['other'] ?? null);
        $this->assertSame([], $logger->cleanLogs());
    }

    /**
     * One language per answer, because `Content-Language` can state one: the title and the violations that do have
     * a translation stay in English too.
     */
    #[DataProvider('provideAViolationWithNoTranslationKeepsTheWholeProblemInEnglishCases')]
    public function testAViolationWithNoTranslationKeepsTheWholeProblemInEnglish(mixed $violation): void
    {
        $problem = $this->refusal(new ProblemViolation('name', 'It is blank.', 'c1', 'It is blank.'), $violation);
        $logger = new BufferingLogger();

        $localised = $this->localiserOf(['It is blank.' => 'Está vacío.'], $logger)->localise($problem, Locale::ES);

        $this->assertSame($problem, $localised->problem);
        $this->assertSame(Locale::EN, $localised->language);
        $this->assertSame([[
            'warning',
            'Violation message not available in the requested language.',
            ['type' => 'validation-failed', 'locale' => 'es', 'failure_class' => null],
        ]], $logger->cleanLogs());
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function provideAViolationWithNoTranslationKeepsTheWholeProblemInEnglishCases(): iterable
    {
        yield 'a sentence the catalogue lacks' => [new ProblemViolation('a', 'Secret 42.', 'c', 'Secret 42.')];
        yield 'a sentence nobody can look up' => [new ProblemViolation('a', 'Secret 42.', 'c')];
        yield 'an entry of another shape' => [['field' => 'a', 'message' => 'Secret 42.', 'code' => 'c']];
    }

    /**
     * @param array<string, string> $violations
     */
    private function localiserOf(array $violations, LoggerInterface $logger): ProblemLocaliser
    {
        return new ProblemLocaliser(
            new InMemoryMessageCatalogue(['validation-failed' => 'No es válido.'] + $violations),
            $logger,
        );
    }

    private function refusal(mixed ...$violations): ProblemDetails
    {
        return new ProblemDetails(
            type: 'validation-failed',
            title: 'Validation failed.',
            status: 422,
            detail: null,
            instance: '0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1a2c',
            correlationId: '0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1a2c',
            extensions: ['violations' => $violations, 'other' => ['x']],
        );
    }

    private function contextOfTheOnlyRecord(BufferingLogger $logger): mixed
    {
        $records = $logger->cleanLogs();
        $this->assertCount(1, $records);
        $record = \reset($records);
        $this->assertIsArray($record);

        return $record[2] ?? null;
    }

    private function problem(?string $detail = null): ProblemDetails
    {
        return new ProblemDetails(
            type: 'bank-not-found',
            title: 'Bank with id <42> not found.',
            status: 404,
            detail: $detail,
            instance: '/api/v1/errors/0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1a2c',
            correlationId: '0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1a2c',
            extensions: ['bankId' => '42'],
        );
    }
}
