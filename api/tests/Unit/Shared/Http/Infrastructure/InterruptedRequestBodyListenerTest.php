<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Http\Infrastructure;

use Erpify\Shared\ErrorContract\Infrastructure\Http\ProblemDetailsFactory;
use Erpify\Shared\Http\Domain\Exception\RequestBodyIncomplete;
use Erpify\Shared\Http\Domain\Exception\RequestBodyTooLarge;
use Erpify\Shared\Http\Infrastructure\InterruptedRequestBodyListener;
use Erpify\Shared\Monitoring\Infrastructure\Sentry\SentryEventFilter;
use Exception;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Sentry\Event;
use Sentry\EventHint;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Throwable;

/**
 * FrankenPHP declares its body exceptions only inside the server, so they are aliased here onto local stand-ins. What
 * a green does NOT prove is that the server still raises these names: `BankLogoThroughCaddyTest` and
 * `UserAvatarThroughCaddyTest` hold the edge's own answer to a cut body.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the listener is held against the contract and the Sentry filter
 */
#[CoversClass(InterruptedRequestBodyListener::class)]
#[CoversClass(RequestBodyIncomplete::class)]
#[CoversClass(RequestBodyTooLarge::class)]
final class InterruptedRequestBodyListenerTest extends TestCase
{
    private const string INCOMPLETE = 'FrankenPHP\RequestBodyIncompleteException';

    private const string TOO_LARGE = 'FrankenPHP\RequestBodyTooLargeException';

    private const string UUID = '0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1a2c';

    /**
     * @param class-string<Throwable> $expected
     */
    #[Test]
    #[DataProvider('provideInterruptedBodyCases')]
    public function anInterruptedBodyIsAClientErrorAndIsNotReported(
        Throwable $throwable,
        string $expected,
        int $status,
        string $type,
    ): void {
        $event = $this->eventFor($throwable);

        (new InterruptedRequestBodyListener())($event);

        $classified = $event->getThrowable();
        $this->assertInstanceOf($expected, $classified);
        $this->assertSame($throwable, $classified->getPrevious());

        $problem = (new ProblemDetailsFactory('prod', new NullLogger()))
            ->fromThrowable($classified, self::UUID, self::UUID)
        ;
        $this->assertSame($status, $problem->status);
        $this->assertSame($type, $problem->type);

        $sentryEvent = Event::createEvent();
        $sentryEvent->setRequest(['url' => 'https://erpify.test/api/v1/probe', 'method' => 'POST']);
        $this->assertNotInstanceOf(
            Event::class,
            (new SentryEventFilter())($sentryEvent, EventHint::fromArray(['exception' => $classified])),
        );
    }

    /**
     * @return iterable<string, array{Throwable, class-string<Throwable>, int, string}>
     */
    public static function provideInterruptedBodyCases(): iterable
    {
        $incomplete = self::serverException(self::INCOMPLETE);
        $tooLarge = self::serverException(self::TOO_LARGE);

        yield 'cut short' => [$incomplete, RequestBodyIncomplete::class, 400, 'invalid-input'];
        yield 'over the bound' => [$tooLarge, RequestBodyTooLarge::class, 413, 'content-too-large'];
        yield 'wrapped by a reader' => [
            new RuntimeException('read failed', 0, $incomplete),
            RequestBodyIncomplete::class,
            400,
            'invalid-input',
        ];
    }

    #[Test]
    public function anUnrelatedFailureIsLeftUntouched(): void
    {
        $unrelated = new RuntimeException('something else');
        $event = $this->eventFor($unrelated);

        (new InterruptedRequestBodyListener())($event);

        $this->assertSame($unrelated, $event->getThrowable());
    }

    private static function serverException(string $name): Throwable
    {
        if (!\class_exists($name, false)) {
            $standIn = self::INCOMPLETE === $name
                ? new class ('Request body incomplete') extends Exception {
                }
                : new class ('Request body too large') extends Exception {
                };
            \class_alias($standIn::class, $name);
        }

        $exception = new $name('from the server');

        if (!$exception instanceof Throwable) {
            throw new RuntimeException($name . ' is not a throwable.');
        }

        return $exception;
    }

    private function eventFor(Throwable $throwable): ExceptionEvent
    {
        return new ExceptionEvent(
            $this->createStub(HttpKernelInterface::class),
            Request::create('/api/v1/backoffice/login', Request::METHOD_POST),
            HttpKernelInterface::MAIN_REQUEST,
            $throwable,
        );
    }
}
