<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Correlation;

use Erpify\Shared\Correlation\Infrastructure\Http\RequestCorrelationScopeListener;
use Erpify\Shared\Correlation\Infrastructure\ScopedCorrelationContext;
use Erpify\Shared\ErrorContract\Infrastructure\Http\EventListener\ExceptionResponder;
use Erpify\Shared\ErrorContract\Infrastructure\Http\ProblemDetailsFactory;
use Erpify\Shared\ErrorContract\Infrastructure\Http\ProblemDetailsResponder;
use Erpify\Shared\Http\Infrastructure\ApiRequestMatcher;
use Erpify\Shared\Http\Infrastructure\CorrelationIdListener;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\Shared\Correlation\Fixtures\RequestPhaseCorrelationProbe;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * One kernel serving several requests, as FrankenPHP's worker mode runs it: a request's id is answered
 * from its first listener to the end of its terminate phase, and nothing the correlation context held for
 * one request, or between two, is answered during or after the next.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(ScopedCorrelationContext::class)]
#[CoversClass(RequestCorrelationScopeListener::class)]
final class CorrelationScopeResetFunctionalTest extends WebTestCase
{
    use ResolvesContainerServices;

    private const string NOT_FOUND_PATH = '/api/v1/no-such-route-for-the-correlation-probe';

    private const string DELIVERY = '019877c2-2a4b-7c9d-9e3f-2b3c4d5e6f7a';

    private const string ABANDONED_REQUEST = '019877c2-3b5c-7dae-af40-3c4d5e6f7a8b';

    private KernelBrowser $client;

    private ScopedCorrelationContext $correlation;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->correlation = $this->service(ScopedCorrelationContext::class);
    }

    #[Test]
    public function aLongLivedKernelCarriesNoIdFromOneRequestIntoTheNext(): void
    {
        $beforeAnyRequest = $this->correlation->current();

        $first = $this->correlationIdOfARequest();
        $afterFirst = $this->correlation->current();
        // A delivery scope nothing closed, as a worker killed mid-message would leave one.
        $this->correlation->enterDelivery(self::DELIVERY);
        // And a request scope nothing closed, as a request killed before its terminate phase would leave one.
        $abandoned = Request::create('/api/v1/health');
        $abandoned->attributes->set(CorrelationIdListener::ATTRIBUTE_KEY, self::ABANDONED_REQUEST);
        $stack = $this->service(RequestStack::class);
        $stack->push($abandoned);
        $this->correlation->enterRequest();
        $stack->pop();

        $second = $this->correlationIdOfARequest();
        $afterSecond = $this->correlation->current();

        $this->assertNotSame($first, $second, 'two requests answered one correlation id');
        $this->assertNotContains($afterFirst, [$first, $second], 'a finished request is still being answered');
        $this->assertNotContains(
            $afterSecond,
            [$first, $second, self::DELIVERY, self::ABANDONED_REQUEST],
            'a finished request, or a delivery or request scope left open before it, is still being answered',
        );
        $this->assertNotSame(
            $beforeAnyRequest,
            $afterSecond,
            'the id minted outside a request survived the reset the kernel runs before serving the next one',
        );
    }

    #[Test]
    public function whatRunsInARequestsTerminatePhaseStillAnswersThatRequestsId(): void
    {
        $probe = $this->service(RequestPhaseCorrelationProbe::class);
        $probe->atTerminate = [];

        $first = $this->correlationIdOfARequest();
        $second = $this->correlationIdOfARequest();

        $this->assertSame(
            [
                ['correlationId' => $first, 'requestOnStack' => false],
                ['correlationId' => $second, 'requestOnStack' => false],
            ],
            $probe->atTerminate,
            "a record written at the end of a request's terminate phase would not carry that request's id",
        );
    }

    #[Test]
    public function theScopeClosesBelowEveryOtherListenerOfTheTerminatePhase(): void
    {
        $listeners = $this->service(EventDispatcherInterface::class)->getListeners(KernelEvents::TERMINATE);
        $last = \end($listeners);

        $this->assertIsArray($last);
        $this->assertInstanceOf(
            RequestCorrelationScopeListener::class,
            $last[0],
            "a listener of kernel.terminate runs after the request's correlation scope has closed",
        );
    }

    #[Test]
    public function theHeaderTheProblemBodyTheErrorLineAndTheContextNameOneId(): void
    {
        $probe = $this->service(RequestPhaseCorrelationProbe::class);
        $probe->atException = [];
        $lines = $this->service(BufferingLogger::class);
        $lines->cleanLogs();

        $this->client->request('GET', self::NOT_FOUND_PATH);

        $response = $this->client->getResponse();
        $header = $response->headers->get(CorrelationIdListener::HEADER_NAME);
        $this->assertIsString($header);
        $this->assertTrue(CorrelationIdListener::isCanonical($header));
        $this->assertSame($header, $this->correlationIdInBodyOf($response));

        $inErrorLines = [];

        foreach ($lines->cleanLogs() as $line) {
            if (\is_array($line) && 'API error response built' === ($line[1] ?? null) && \is_array($line[2] ?? null)) {
                $inErrorLines[] = $line[2]['correlation_id'] ?? null;
            }
        }

        $this->assertSame([$header], $inErrorLines);
        $this->assertSame(
            [$header],
            $probe->atException,
            'what the log processor would have put on a record of this request is not the id it answered with',
        );
    }

    #[Test]
    public function anExceptionRaisedInASubRequestIsReportedUnderItsMainRequestsId(): void
    {
        $main = Request::create('/api/v1/health');
        $main->attributes->set(CorrelationIdListener::ATTRIBUTE_KEY, self::DELIVERY);
        $sub = Request::create(self::NOT_FOUND_PATH);
        $stack = $this->service(RequestStack::class);
        $stack->push($main);
        $stack->push($sub);
        $kernel = self::$kernel;
        $this->assertInstanceOf(HttpKernelInterface::class, $kernel);
        $event = new ExceptionEvent($kernel, $sub, HttpKernelInterface::SUB_REQUEST, new NotFoundHttpException());

        try {
            (new ExceptionResponder(
                $this->service(ProblemDetailsFactory::class),
                $this->service(ProblemDetailsResponder::class),
                new Logger('app'),
                $this->service(ApiRequestMatcher::class),
                $this->correlation,
            ))($event);
        } finally {
            $stack->pop();
            $stack->pop();
        }

        $response = $event->getResponse();
        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame(self::DELIVERY, $this->correlationIdInBodyOf($response));
    }

    private function correlationIdOfARequest(): string
    {
        $this->client->request('GET', '/api/v1/health');
        $id = $this->client->getResponse()->headers->get(CorrelationIdListener::HEADER_NAME);
        $this->assertIsString($id);

        return $id;
    }

    private function correlationIdInBodyOf(Response $response): mixed
    {
        $body = \json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($body);

        return $body['correlation-id'] ?? null;
    }
}
