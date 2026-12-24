<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Correlation;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Backoffice\Bank\Domain\Event\BankCreatedDomainEvent;
use Erpify\Backoffice\Bank\Domain\Event\BankSnapshot;
use Erpify\Documents\Document\Infrastructure\Messenger\ScanDocumentMessage;
use Erpify\Shared\Audit\Application\AuditEntryFactory;
use Erpify\Shared\Audit\Domain\AuditLevel;
use Erpify\Shared\Clock\Infrastructure\SystemClockInitializer;
use Erpify\Shared\Correlation\Application\CorrelationContext;
use Erpify\Shared\Correlation\Infrastructure\Messenger\CorrelateWorkerDeliveryListener;
use Erpify\Shared\Correlation\Infrastructure\Messenger\CorrelationIdStamp;
use Erpify\Shared\Correlation\Infrastructure\Messenger\StampCorrelationIdMiddleware;
use Erpify\Shared\Correlation\Infrastructure\Monolog\CorrelationIdProcessor;
use Erpify\Shared\Correlation\Infrastructure\ScopedCorrelationContext;
use Erpify\Shared\Event\Application\EventStore;
use Erpify\Shared\Http\Infrastructure\CorrelationIdListener;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\Shared\Correlation\Fixtures\CorrelationProbeMessage;
use Erpify\Tests\Functional\Shared\Correlation\Fixtures\CorrelationProbeRig;
use Monolog\Logger;
use Monolog\LogRecord;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\TransportInterface;
use Symfony\Component\Scheduler\Generator\MessageGenerator;
use Symfony\Component\Scheduler\Messenger\SchedulerTransport;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;

/**
 * One user action followed across the queue: the id of the request that published a message is the id its
 * handler runs under, on an in-memory transport that serialises and on the real Doctrine one, through a
 * real worker.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(ScopedCorrelationContext::class)]
#[CoversClass(StampCorrelationIdMiddleware::class)]
#[CoversClass(CorrelateWorkerDeliveryListener::class)]
#[CoversClass(CorrelationIdProcessor::class)]
final class CorrelationPropagationFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;

    private const string REQUEST_A = '019877c2-1f3a-7b8c-8d2e-1a2b3c4d5e6f';

    private const string REQUEST_B = '019877c2-2a4b-7c9d-9e3f-2b3c4d5e6f7a';

    private Connection $connection;

    private CorrelationContext $correlation;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = $this->service(EntityManagerInterface::class)->getConnection();
        $this->correlation = $this->service(CorrelationContext::class);
        CorrelationProbeRig::purge($this->connection);
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            CorrelationProbeRig::purge($this->connection);
        }
        parent::tearDown();
    }

    #[Test]
    #[DataProvider('transports')]
    public function aHandlerRunsUnderTheIdOfTheRequestThatPublishedItsMessage(string $transport): void
    {
        $sealed = [];
        $rig = $this->rig($transport, function () use (&$sealed): void {
            $sealed[] = $this->service(AuditEntryFactory::class)
                ->create('CORRELATION_PROBED', AuditLevel::ACTIVITY)
                ->provenance->correlationId
            ;
        });

        $this->publishDuringRequest($rig, self::REQUEST_A);
        $rig->consume(1);

        $this->assertSame([self::REQUEST_A], $rig->handledIds());
        $this->assertSame([self::REQUEST_A], $sealed, 'an audit row a handler writes joins the request that caused it');
        $this->assertNotSame(
            self::REQUEST_A,
            $this->correlation->current(),
            'the worker went on answering a delivery it had finished with',
        );
    }

    #[Test]
    #[DataProvider('transports')]
    public function aMessageAHandlerPublishesInheritsTheIdOfItsCause(string $transport): void
    {
        $rig = $this->rig($transport, static function (CorrelationProbeMessage $message, MessageBus $bus): void {
            if ('cause' === $message->step) {
                $bus->dispatch(new CorrelationProbeMessage('consequence'));
            }
        });

        $this->publishDuringRequest($rig, self::REQUEST_A);
        $rig->consume(2);

        $this->assertSame(
            [
                ['step' => 'cause', 'correlationId' => self::REQUEST_A],
                ['step' => 'consequence', 'correlationId' => self::REQUEST_A],
            ],
            $rig->handled(),
        );
    }

    #[Test]
    #[DataProvider('transports')]
    public function eachDeliveryRunsUnderItsOwnIdAndNoneInheritsThePreviousOnes(string $transport): void
    {
        $rig = $this->rig($transport);

        $this->publishDuringRequest($rig, self::REQUEST_A, 'a');
        $this->publishDuringRequest($rig, self::REQUEST_B, 'b');
        // Two messages that reached the queue with no stamp, as one queued by a release that did not stamp.
        $rig->transport()->send(new Envelope(new CorrelationProbeMessage('unstamped-1')));
        $rig->transport()->send(new Envelope(new CorrelationProbeMessage('unstamped-2')));
        $rig->consume(4);

        // Keyed by step, never by position: the Doctrine transport orders by `available_at`, which has a
        // resolution of one second, so messages queued within the same second are delivered in no promised order.
        $idByStep = \array_column($rig->handled(), 'correlationId', 'step');

        $this->assertCount(4, $idByStep);
        $this->assertSame(self::REQUEST_A, $idByStep['a'] ?? null);
        $this->assertSame(self::REQUEST_B, $idByStep['b'] ?? null);
        $this->assertContainsOnlyCanonicalIds(\array_values($idByStep));
        $this->assertCount(4, \array_unique($idByStep), 'a delivery ran under a stale id');
    }

    #[Test]
    #[DataProvider('transports')]
    public function aRetryAndTheDeadLetterKeepTheIdAndSoDoTheWorkersOwnRecords(string $transport): void
    {
        $rig = $this->rig($transport, static function (): never {
            throw new RuntimeException('the handler failed');
        });

        $this->publishDuringRequest($rig, self::REQUEST_A);
        $rig->consume(2);

        $this->assertSame([self::REQUEST_A, self::REQUEST_A], $rig->handledIds(), 'the retry ran under another id');

        $entries = $rig->deadLetters()->entries();
        $this->assertCount(1, $entries, 'the message did not reach the failure queue after its last retry');
        $this->assertSame(self::REQUEST_A, $entries[0]->correlationId);

        $failures = \array_values(\array_filter(
            $rig->records->getRecords(),
            static fn (LogRecord $record): bool => \str_starts_with($record->message, 'Error thrown while handling'),
        ));
        $this->assertCount(2, $failures, 'the worker did not report both failed attempts');

        foreach ($failures as $failure) {
            $this->assertSame(
                self::REQUEST_A,
                $failure->extra[CorrelationIdProcessor::EXTRA_KEY] ?? null,
                "a record the worker wrote about a failed delivery does not carry that delivery's id",
            );
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function transports(): iterable
    {
        yield 'in-memory, serialised' => ['in-memory'];
        yield 'doctrine' => ['doctrine'];
    }

    #[Test]
    public function aSchedulerTickRunsUnderAnIdOfItsOwn(): void
    {
        $rig = $this->rig('in-memory');
        $clock = new MockClock('2017-03-08 14:22:37');
        $schedule = (new Schedule())->add(RecurringMessage::every('1 second', new CorrelationProbeMessage('tick')));
        $scheduler = new SchedulerTransport(new MessageGenerator($schedule, 'correlation_probe', $clock));
        // The first read only sets the checkpoint; ticks are due from the second on.
        \iterator_to_array($scheduler->get());
        $clock->sleep(2);

        $ofProcess = $this->correlation->current();
        $rig->consume(2, $scheduler);

        $ids = $rig->handledIds();
        $this->assertCount(2, $ids);
        $this->assertContainsOnlyCanonicalIds($ids);
        $this->assertCount(3, \array_unique([$ofProcess, ...$ids]), "two ticks shared an id, or the worker's");
    }

    #[Test]
    public function onlyTheClockIsSetBeforeTheDeliveryScopeOpens(): void
    {
        $ahead = [];

        foreach ($this->applicationDispatcher()->getListeners(WorkerMessageReceivedEvent::class) as $listener) {
            $subscriber = \is_array($listener) ? $listener[0] : $listener;
            $this->assertIsObject($subscriber);

            if ($subscriber instanceof CorrelateWorkerDeliveryListener) {
                break;
            }

            $ahead[] = $subscriber::class;
        }

        $this->assertSame(
            [SystemClockInitializer::class],
            $ahead,
            'a listener of the delivery runs before its correlation scope is open, so a record it writes '
            . 'carries the id of the worker rather than of the message',
        );
    }

    #[Test]
    public function theDefaultBusStampsWhatItQueuesWithTheRequestsId(): void
    {
        $bus = self::getContainer()->get('messenger.bus.default');
        $this->assertInstanceOf(MessageBusInterface::class, $bus);
        $async = self::getContainer()->get('messenger.transport.async');
        $this->assertInstanceOf(InMemoryTransport::class, $async);

        $this->connection->beginTransaction();

        try {
            $this->duringRequest(
                self::REQUEST_A,
                static fn (): Envelope => $bus->dispatch(new ScanDocumentMessage(Uuid::generate())),
            );
        } finally {
            $this->connection->rollBack();
        }

        $queued = \array_values($async->getSent());
        $this->assertCount(1, $queued);
        $this->assertSame(
            [self::REQUEST_A],
            \array_map(
                static fn (Envelope $envelope): ?string => $envelope->last(CorrelationIdStamp::class)?->correlationId,
                $queued,
            ),
        );
    }

    #[Test]
    public function anEventStoreRowRecordsTheIdOfTheRequestThatPublishedIt(): void
    {
        $event = new BankCreatedDomainEvent(
            Uuid::generate(),
            new BankSnapshot('Correlated Bank', 'CORR', '2017-03-08T14:22:37+00:00', '2017-03-08T14:22:37+00:00'),
        );

        $this->connection->beginTransaction();

        try {
            $this->duringRequest(self::REQUEST_A, fn () => $this->service(EventStore::class)->append($event));

            $recorded = $this->connection->fetchOne(
                "SELECT metadata->>'correlation_id' FROM event_store WHERE event_id = :eventId",
                ['eventId' => $event->eventId()],
            );
        } finally {
            $this->connection->rollBack();
        }

        $this->assertSame(self::REQUEST_A, $recorded);
    }

    #[Test]
    public function everyChannelsRecordsCarryTheCurrentId(): void
    {
        foreach (['monolog.logger', 'monolog.logger.messenger', 'monolog.logger.observability'] as $id) {
            $this->assertNotEmpty($this->correlationProcessorsOf($id), $id . ' has no correlation processor');
        }
    }

    private function publishDuringRequest(CorrelationProbeRig $rig, string $correlationId, string $step = 'cause'): void
    {
        $this->duringRequest(
            $correlationId,
            static fn (): Envelope => $rig->bus()->dispatch(new CorrelationProbeMessage($step)),
        );
    }

    private function duringRequest(string $correlationId, Closure $act): void
    {
        $request = new Request();
        $request->attributes->set(CorrelationIdListener::ATTRIBUTE_KEY, $correlationId);
        $stack = $this->service(RequestStack::class);
        $stack->push($request);

        try {
            $act();
        } finally {
            $stack->pop();
        }
    }

    /**
     * @param (Closure(CorrelationProbeMessage, MessageBus): void)|null $onHandle
     */
    private function rig(string $transport, ?Closure $onHandle = null): CorrelationProbeRig
    {
        return new CorrelationProbeRig(
            $this->transport($transport),
            $this->correlation,
            $this->applicationDispatcher(),
            $this->connection,
            $this->correlationProcessorsOf('monolog.logger.messenger'),
            $onHandle ?? static function (): void {
            },
        );
    }

    private function applicationDispatcher(): EventDispatcherInterface
    {
        $dispatcher = self::getContainer()->get('event_dispatcher');
        $this->assertInstanceOf(EventDispatcherInterface::class, $dispatcher);

        return $dispatcher;
    }

    /**
     * @param list<string> $ids
     */
    private function assertContainsOnlyCanonicalIds(array $ids): void
    {
        foreach ($ids as $id) {
            $this->assertTrue(CorrelationIdListener::isCanonical($id), $id . ' is not a canonical correlation id');
        }
    }

    private function transport(string $name): TransportInterface
    {
        return 'doctrine' === $name
            ? CorrelationProbeRig::doctrineTransport($this->connection)
            : CorrelationProbeRig::inMemoryTransport();
    }

    /**
     * @return list<CorrelationIdProcessor>
     */
    private function correlationProcessorsOf(string $loggerId): array
    {
        $logger = self::getContainer()->get($loggerId);
        $this->assertInstanceOf(Logger::class, $logger);

        return \array_values(\array_filter(
            $logger->getProcessors(),
            static fn (callable $processor): bool => $processor instanceof CorrelationIdProcessor,
        ));
    }
}
