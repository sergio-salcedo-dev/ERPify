<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\ErrorContract\Application;

use Erpify\Shared\ErrorContract\Application\ProblemDetails;
use Erpify\Shared\ErrorContract\Application\ProblemLocaliser;
use Erpify\Shared\I18n\Domain\Locale;
use Erpify\Tests\Double\I18n\InMemoryMessageCatalogue;
use PHPUnit\Framework\Attributes\CoversClass;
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
