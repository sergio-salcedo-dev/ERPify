<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\ErrorContract\Infrastructure\Http\EventListener;

use Erpify\Shared\ErrorContract\Infrastructure\Http\ProblemDetailsResponder;
use Erpify\Shared\Monitoring\Infrastructure\Sentry\SentryBeforeSend;
use Erpify\Shared\Monitoring\Infrastructure\Sentry\SentryEventFilter;
use Erpify\Shared\Monitoring\Infrastructure\Sentry\SentryEventScrubber;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Tests\Double\Correlation\FixedCorrelationContext;
use Erpify\Tests\Functional\Shared\ErrorContract\Infrastructure\Http\EventListener\Fixtures\RaisedExceptionEvents;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\ExceptionDataBag;
use Sentry\SentryBundle\EventListener\ErrorListener;
use Sentry\State\Hub;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The language of an answer reaches its title, its violation messages and two headers, and nothing a machine or an
 * operator reads: the same failure asked for in English and in Spanish leaves the same per-error record and the same
 * tracker event. The warning about a sentence with no translation is a record of its own, which these failures do not
 * cause.
 *
 * The tracker's bundle is not registered in this environment, so its own listener is handed the exception event the
 * request raised, once the answer is written.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(ProblemDetailsResponder::class)]
final class LocalisedProblemMachineContractFunctionalTest extends WebTestCase
{
    /** What differs between any two occurrences of one failure, whatever their language. */
    private const array PER_OCCURRENCE = ['instance', 'correlation_id', 'correlation-id'];

    #[DataProvider('provideTheSameFailureIsRecordedAlikeInBothLanguagesCases')]
    public function testTheSameFailureIsRecordedAlikeInBothLanguages(string $uri, string $spanishTitle): void
    {
        [$english, $englishLog, $englishEvent] = $this->failureIn($uri, 'en');
        [$spanish, $spanishLog, $spanishEvent] = $this->failureIn($uri, 'es');

        $this->assertNotSame([], $englishLog);
        $this->assertSame($englishLog, $spanishLog);
        $this->assertNotSame([], $englishEvent['exceptions']);
        $this->assertSame($englishEvent, $spanishEvent);

        $englishBody = $this->bodyOf($english);
        $spanishBody = $this->bodyOf($spanish);
        $this->assertSame($spanishTitle, $spanishBody['title'] ?? null);
        $this->assertNotSame($spanishTitle, $englishBody['title'] ?? null);
        $this->assertSame(\array_keys($englishBody), \array_keys($spanishBody));
        unset($englishBody['title'], $spanishBody['title']);
        $this->assertSame($this->withoutMessages($englishBody), $this->withoutMessages($spanishBody));

        foreach ($this->messagesOf($spanishBody) as $index => $message) {
            $this->assertNotSame($message, $this->messagesOf($englishBody)[$index] ?? null);
        }

        $this->assertSame($english->getStatusCode(), $spanish->getStatusCode());
        $this->assertSame('en', $english->headers->get('Content-Language'));
        $this->assertSame('es', $spanish->headers->get('Content-Language'));
        $this->assertContains('Accept-Language', $english->getVary());
        $this->assertContains('Accept-Language', $spanish->getVary());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideTheSameFailureIsRecordedAlikeInBothLanguagesCases(): iterable
    {
        yield 'a domain exception' => [
            '/api/test/_throw-not-found',
            'No se ha encontrado el recurso solicitado.',
        ];
        yield 'a violation list, whose messages are worded too' => [
            '/api/test/_throw-validation',
            'Algunos datos no son válidos.',
        ];
        yield 'an unhandled exception' => ['/api/test/_throw-runtime', 'Se ha producido un error inesperado.'];
    }

    /**
     * @return array{
     *     Response,
     *     array<array-key, mixed>,
     *     array{message: string|null, tags: array<string, string>, exceptions: list<array{string, string}>},
     * }
     */
    private function failureIn(string $uri, string $language): array
    {
        self::ensureKernelShutdown();
        $browser = self::createClient();
        $logger = self::getContainer()->get(BufferingLogger::class);
        $this->assertInstanceOf(BufferingLogger::class, $logger);
        $browser->request(Request::METHOD_GET, $uri, server: ['HTTP_ACCEPT_LANGUAGE' => $language]);

        $sent = $this->trackerEventOf();

        return [
            $browser->getResponse(),
            $this->withoutOccurrence($logger->cleanLogs()),
            [
                'message' => $sent->getMessage(),
                'tags' => $sent->getTags(),
                'exceptions' => \array_map(
                    static fn (ExceptionDataBag $exception): array => [
                        $exception->getType(),
                        $exception->getValue(),
                    ],
                    \array_values($sent->getExceptions()),
                ),
            ],
        ];
    }

    private function trackerEventOf(): Event
    {
        $raised = self::getContainer()->get(RaisedExceptionEvents::class);
        $this->assertInstanceOf(RaisedExceptionEvents::class, $raised);
        $events = $raised->all();
        $this->assertCount(1, $events);

        $sent = null;
        (new ErrorListener($this->hubSendingTo(static function (Event $event) use (&$sent): void {
            $sent = $event;
        })))->handleExceptionEvent($events[0]);

        $this->assertInstanceOf(Event::class, $sent);

        return $sent;
    }

    /**
     * @param callable(Event): void $receive
     */
    private function hubSendingTo(callable $receive): Hub
    {
        $transport = $this->createStub(TransportInterface::class);
        $transport->method('send')->willReturnCallback(static function (Event $event) use ($receive): Result {
            $receive($event);

            return new Result(ResultStatus::success(), $event);
        });

        return new Hub(ClientBuilder::create([
            'dsn' => 'https://public@sentry.invalid/1',
            'default_integrations' => false,
            'before_send' => new SentryBeforeSend(
                new SentryEventFilter(),
                new SentryEventScrubber(),
                new FixedCorrelationContext(),
                new ScopedTenantContext(),
            ),
        ])->setTransport($transport)->getClient());
    }

    /**
     * @return array<array-key, mixed>
     */
    private function bodyOf(Response $response): array
    {
        $body = \json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($body);

        return $this->withoutOccurrence($body);
    }

    /**
     * @param array<array-key, mixed> $body
     *
     * @return list<mixed>
     */
    private function messagesOf(array $body): array
    {
        return \is_array($body['violations'] ?? null) ? \array_column($body['violations'], 'message') : [];
    }

    /**
     * @param array<array-key, mixed> $body
     *
     * @return array<array-key, mixed>
     */
    private function withoutMessages(array $body): array
    {
        foreach (\array_keys($this->messagesOf($body)) as $index) {
            $body = \array_replace_recursive($body, ['violations' => [$index => ['message' => '*']]]);
        }

        return $body;
    }

    /**
     * @param array<array-key, mixed> $record
     *
     * @return array<array-key, mixed>
     */
    private function withoutOccurrence(array $record): array
    {
        foreach ($record as $key => $value) {
            if (\in_array($key, self::PER_OCCURRENCE, true)) {
                $this->assertIsString($value);
                $record[$key] = '*';
            } elseif (\is_array($value)) {
                $record[$key] = $this->withoutOccurrence($value);
            }
        }

        return $record;
    }
}
