<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Correlation;

use ArrayObject;
use Erpify\Shared\Correlation\Application\CorrelationContext;
use Erpify\Shared\Correlation\Infrastructure\Messenger\CorrelateWorkerDeliveryListener;
use Erpify\Shared\Correlation\Infrastructure\Messenger\CorrelationIdStamp;
use Erpify\Shared\Correlation\Infrastructure\Messenger\StampCorrelationIdMiddleware;
use Erpify\Shared\Correlation\Infrastructure\Monolog\CorrelationIdProcessor;
use Erpify\Shared\Correlation\Infrastructure\ScopedCorrelationContext;
use Erpify\Shared\Http\Infrastructure\CorrelationIdListener;
use Erpify\Shared\Monitoring\Infrastructure\Sentry\SentryBeforeSend;
use Erpify\Shared\Monitoring\Infrastructure\Sentry\SentryEventFilter;
use Erpify\Shared\Monitoring\Infrastructure\Sentry\SentryEventScrubber;
use Erpify\Tests\Functional\Shared\Correlation\Fixtures\CorrelationProbeMessage;
use Erpify\Tests\Functional\Shared\Correlation\Fixtures\CorrelationProbeRig;
use Erpify\Tests\Functional\Shared\Correlation\Fixtures\DrivesCorrelationProbes;
use LogicException;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\SentryBundle\EventListener\MessengerListener;
use Sentry\State\Hub;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface as SentryTransport;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\SendMessageMiddleware;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\Sender\SendersLocator;
use Symfony\Component\Messenger\Transport\Sync\SyncTransport;

/**
 * The edges of a delivery's correlation scope: what is written after the bus has returned, a delivery
 * that fails before the bus could stamp it, a message brought back from the failure queue, the error
 * report of a failed delivery, and a message that never leaves the process.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(ScopedCorrelationContext::class)]
#[CoversClass(StampCorrelationIdMiddleware::class)]
#[CoversClass(CorrelateWorkerDeliveryListener::class)]
final class CorrelationDeliveryBoundaryFunctionalTest extends KernelTestCase
{
    use DrivesCorrelationProbes;

    private const string REQUEST_A = '019877c2-1f3a-7b8c-8d2e-1a2b3c4d5e6f';

    #[Test]
    public function theReportOfATransactionAHandlerLeakedCarriesThatDeliverysId(): void
    {
        $observability = self::getContainer()->get('monolog.logger.observability');
        $this->assertInstanceOf(Logger::class, $observability);
        $records = new TestHandler();
        $observability->pushHandler($records);
        $rig = $this->rig('in-memory', fn () => $this->connection->beginTransaction());

        try {
            $this->publishDuringRequest($rig, self::REQUEST_A);
            $rig->consume(1);
        } finally {
            $observability->popHandler();

            while ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
        }

        $reports = \array_values(\array_filter(
            $records->getRecords(),
            static fn (LogRecord $record): bool => 'worker_message' === ($record->context['boundary'] ?? null),
        ));
        $this->assertCount(1, $reports, 'the leaked transaction was not reported');
        $this->assertSame(
            self::REQUEST_A,
            $reports[0]->extra[CorrelationIdProcessor::EXTRA_KEY] ?? null,
            'the scope closed before the worker boundary reported what the delivery leaked',
        );
    }

    #[Test]
    public function noApplicationListenerRunsAfterTheDeliveryScopeCloses(): void
    {
        $after = null;

        foreach ($this->applicationDispatcher()->getListeners(WorkerRunningEvent::class) as $listener) {
            $subscriber = \is_array($listener) ? $listener[0] : $listener;
            $this->assertIsObject($subscriber);

            if ($subscriber instanceof CorrelateWorkerDeliveryListener) {
                $after = [];

                continue;
            }

            if (null !== $after && \str_starts_with($subscriber::class, 'Erpify\\')) {
                $after[] = $subscriber::class;
            }
        }

        $this->assertSame(
            [],
            $after,
            'an application listener of the worker moving on runs after the scope closed (or the scope is '
            . 'never closed at all), so a record it writes about the delivery carries the worker\'s id',
        );
    }

    #[Test]
    public function anUnstampedDeliveryThatFailsBeforeTheBusStampsItKeepsOneIdToItsDeadLetter(): void
    {
        $seen = [];
        $failsOnReceipt = new class ($this->correlation, $seen) implements MiddlewareInterface {
            /**
             * @param list<string> $seen
             */
            public function __construct(private readonly CorrelationContext $correlation, private array &$seen)
            {
            }

            public function handle(Envelope $envelope, StackInterface $stack): Envelope
            {
                if ($envelope->last(ReceivedStamp::class) instanceof ReceivedStamp) {
                    $this->seen[] = $this->correlation->current();

                    throw new RuntimeException('a middleware ahead of the stamping one failed');
                }

                return $stack->next()->handle($envelope, $stack);
            }
        };
        $rig = $this->rig('in-memory', null, [$failsOnReceipt]);
        $rig->transport()->send(new Envelope(new CorrelationProbeMessage()));

        $rig->consume(2);

        $this->assertCount(2, $seen);
        $this->assertTrue(CorrelationIdListener::isCanonical($seen[0]));
        $this->assertSame($seen[0], $seen[1], 'the retry ran under another id than the attempt it retries');

        $entries = $rig->deadLetters()->entries();
        $this->assertCount(1, $entries);
        $this->assertSame($seen[0], $entries[0]->correlationId);
    }

    #[Test]
    public function aDeliveryCarryingAStampThatIsNotCanonicalDeadLettersUnderTheIdItRanWith(): void
    {
        $rig = $this->rig('in-memory', static function (): never {
            throw new RuntimeException('the handler failed');
        });
        $rig->transport()->send(new Envelope(new CorrelationProbeMessage(), [new CorrelationIdStamp('by-hand')]));

        $rig->consume(2);

        $ids = $rig->handledIds();
        $this->assertCount(2, $ids);
        $this->assertTrue(CorrelationIdListener::isCanonical($ids[0]));
        $this->assertSame($ids[0], $ids[1]);

        $entries = $rig->deadLetters()->entries();
        $this->assertCount(1, $entries);
        $this->assertSame($ids[0], $entries[0]->correlationId);
    }

    #[Test]
    public function aMessageBroughtBackFromTheFailureQueueRunsUnderItsOriginalId(): void
    {
        $attempts = 0;
        $rig = $this->rig('doctrine', static function () use (&$attempts): void {
            if (++$attempts <= 2) {
                throw new RuntimeException('the handler failed');
            }
        });

        $this->publishDuringRequest($rig, self::REQUEST_A);
        $rig->consume(2);
        $this->assertCount(1, $rig->deadLetters()->entries(), 'the message never reached the failure queue');

        $rig->consume(1, $rig->failedTransport());

        $this->assertSame([self::REQUEST_A, self::REQUEST_A, self::REQUEST_A], $rig->handledIds());
    }

    #[Test]
    public function theErrorReportOfAFailedDeliveryIsTaggedWithItsId(): void
    {
        /** @var ArrayObject<int, Event> $sent */
        $sent = new ArrayObject();
        $transport = $this->createStub(SentryTransport::class);
        $transport->method('send')->willReturnCallback(static function (Event $event) use ($sent): Result {
            $sent->append($event);

            return new Result(ResultStatus::success(), $event);
        });
        $transport->method('close')->willReturn(new Result(ResultStatus::success()));
        $hub = new Hub(ClientBuilder::create([
            'dsn' => 'https://public@sentry.invalid/1',
            'default_integrations' => false,
            'before_send' => new SentryBeforeSend(
                new SentryEventFilter(),
                new SentryEventScrubber(),
                $this->correlation,
            ),
        ])->setTransport($transport)->getClient());

        $rig = $this->rig('in-memory', static function (): never {
            throw new RuntimeException('the handler failed');
        });
        $rig->onFailure((new MessengerListener($hub))->handleWorkerMessageFailedEvent(...));

        $this->publishDuringRequest($rig, self::REQUEST_A);
        $rig->consume(1);

        $this->assertGreaterThanOrEqual(1, $sent->count(), 'the failed delivery was not reported');

        foreach ($sent as $event) {
            $this->assertSame(self::REQUEST_A, $event->getTags()[SentryBeforeSend::CORRELATION_TAG] ?? null);
        }
    }

    #[Test]
    public function aMessageHandledInProcessRunsInsideItsPublishersScope(): void
    {
        $handled = [];
        // The sync transport dispatches back into the bus that sends to it, so it is handed the bus late.
        $late = new class implements MessageBusInterface {
            public ?MessageBusInterface $bus = null;

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                return $this->bus?->dispatch($message, $stamps) ?? throw new LogicException('no bus yet');
            }
        };
        $senders = new SendersLocator(
            [CorrelationProbeMessage::class => ['sync']],
            new ServiceLocator(['sync' => static fn (): SyncTransport => new SyncTransport($late)]),
        );
        $bus = new MessageBus([
            new StampCorrelationIdMiddleware($this->correlation),
            new SendMessageMiddleware($senders),
            new HandleMessageMiddleware(new HandlersLocator([
                CorrelationProbeMessage::class => [function () use (&$handled): void {
                    $handled[] = $this->correlation->current();
                }],
            ])),
        ]);
        $late->bus = $bus;

        $this->duringRequest(self::REQUEST_A, static fn (): Envelope => $bus->dispatch(new CorrelationProbeMessage()));

        $this->assertSame([self::REQUEST_A], $handled);
        $this->assertNotSame(
            self::REQUEST_A,
            $this->correlation->current(),
            'handling in process opened a delivery scope, and nothing in process closes one',
        );
    }
}
