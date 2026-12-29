<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Correlation\Fixtures;

use Closure;
use Doctrine\DBAL\Connection;
use Erpify\Shared\Correlation\Application\CorrelationContext;
use Erpify\Shared\Correlation\Infrastructure\Messenger\StampCorrelationIdMiddleware;
use Erpify\Shared\Event\Infrastructure\Messenger\MessengerDeadLetterReader;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Monolog\Processor\ProcessorInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\PostgreSqlConnection;
use Symfony\Component\Messenger\Command\FailedMessagesRetryCommand;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\EventListener\SendFailedMessageForRetryListener;
use Symfony\Component\Messenger\EventListener\SendFailedMessageToFailureTransportListener;
use Symfony\Component\Messenger\EventListener\StopWorkerOnMessageLimitListener;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\FailedMessageProcessingMiddleware;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\SendMessageMiddleware;
use Symfony\Component\Messenger\Retry\MultiplierRetryStrategy;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;
use Symfony\Component\Messenger\Transport\Sender\SendersLocator;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Transport\TransportInterface;
use Symfony\Component\Messenger\Worker;

/**
 * A bus, a transport and a worker of the case's own, built from Messenger's real parts around the
 * application's: the stamping middleware over the container's correlation context, and whatever the
 * application subscribes to the worker's delivery events, read off the container's dispatcher rather than
 * constructed here — so a listener the container no longer registers is a listener this rig never calls.
 * That the default bus runs the middleware is a separate case, asked of the bus itself.
 *
 * The retry and failure listeners are Messenger's own, on a strategy with no delay and one retry, and the
 * failure queue is a real Doctrine one so the dead-letter reader can list it. Records the worker and those
 * listeners write go through a logger carrying the container's log processors.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 * @SuppressWarnings("PHPMD.TooManyPublicMethods")
 */
final class CorrelationProbeRig
{
    public const string TRANSPORT = 'correlation_probe';

    public const string FAILED_QUEUE = 'correlation_probe_failed';

    /**
     * The worker events whose application listeners the rig runs as the container registers them.
     */
    private const array APPLICATION_EVENTS = [
        WorkerMessageReceivedEvent::class,
        WorkerMessageFailedEvent::class,
        WorkerRunningEvent::class,
    ];

    public readonly TestHandler $records;

    /**
     * @var list<array{step: string, correlationId: string}>
     */
    private array $handled = [];

    private readonly MessageBus $bus;

    private readonly DoctrineTransport $failed;

    private readonly Logger $logger;

    /**
     * @var list<callable(WorkerMessageFailedEvent): void>
     */
    private array $failureListeners = [];

    /**
     * @param Closure(CorrelationProbeMessage, MessageBus): void $onHandle   what the handler does besides recording
     * @param iterable<ProcessorInterface>                       $processors
     * @param list<MiddlewareInterface>                          $ahead      middleware run before the stamping one
     */
    public function __construct(
        private readonly TransportInterface $transport,
        private readonly CorrelationContext $correlation,
        private readonly EventDispatcherInterface $applicationDispatcher,
        private readonly Connection $connection,
        iterable $processors,
        private readonly Closure $onHandle,
        array $ahead = [],
    ) {
        $this->records = new TestHandler();
        $this->logger = new Logger('messenger', [$this->records], \iterator_to_array($processors, false));
        $this->failed = self::doctrineTransport($connection, self::FAILED_QUEUE);

        $this->bus = new MessageBus([
            new FailedMessageProcessingMiddleware([self::FAILED_QUEUE]),
            ...$ahead,
            new StampCorrelationIdMiddleware($this->correlation),
            new SendMessageMiddleware($this->senders()),
            new HandleMessageMiddleware(new HandlersLocator([CorrelationProbeMessage::class => [$this->handle(...)]])),
        ]);
    }

    public static function inMemoryTransport(): InMemoryTransport
    {
        return new InMemoryTransport(new PhpSerializer());
    }

    public static function doctrineTransport(Connection $connection, string $queue = self::TRANSPORT): DoctrineTransport
    {
        return new DoctrineTransport(
            new PostgreSqlConnection(
                [
                    'table_name' => 'messenger_messages',
                    'queue_name' => $queue,
                    'auto_setup' => false,
                    'use_notify' => false,
                ],
                $connection,
            ),
            new PhpSerializer(),
        );
    }

    public static function purge(Connection $connection): void
    {
        $connection->executeStatement(
            'DELETE FROM messenger_messages WHERE queue_name IN (?, ?)',
            [self::TRANSPORT, self::FAILED_QUEUE],
        );
    }

    /**
     * The Doctrine transport serves by `available_at`, whose resolution is one second, so messages queued within the
     * same second have no order. This puts what is queued a minute ahead of what is queued next.
     */
    public static function moveQueuedAhead(Connection $connection): void
    {
        $connection->executeStatement(
            "UPDATE messenger_messages SET available_at = available_at - interval '1 minute' WHERE queue_name = ?",
            [self::TRANSPORT],
        );
    }

    public function bus(): MessageBus
    {
        return $this->bus;
    }

    public function transport(): TransportInterface
    {
        return $this->transport;
    }

    public function failedTransport(): DoctrineTransport
    {
        return $this->failed;
    }

    /**
     * Subscribes a listener of the worker's failure event beside Messenger's own, at its default priority.
     *
     * @param callable(WorkerMessageFailedEvent): void $listener
     */
    public function onFailure(callable $listener): void
    {
        $this->failureListeners[] = $listener;
    }

    public function deadLetters(): MessengerDeadLetterReader
    {
        return new MessengerDeadLetterReader($this->failed);
    }

    /**
     * Consumes exactly `$deliveries` deliveries from `$receiver` (the rig's transport when omitted), with a
     * wall-clock backstop so a case that queued fewer fails on its assertion rather than hanging.
     */
    public function consume(int $deliveries, ?ReceiverInterface $receiver = null): void
    {
        $dispatcher = $this->workerDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener($deliveries));

        (new Worker([self::TRANSPORT => $receiver ?? $this->transport], $this->bus, $dispatcher, $this->logger))
            ->run(['sleep' => 1000, 'time_limit' => 5])
        ;
    }

    /**
     * Consumes the failure queue as `messenger:consume failed` does, until it has nothing left to offer. Its
     * transport is a new one, as a process's is: one that found the queue empty does not look again for a while.
     */
    public function consumeDeadLetters(): void
    {
        $dispatcher = $this->workerDispatcher();
        $dispatcher->addListener(WorkerRunningEvent::class, static function (WorkerRunningEvent $event): void {
            if ($event->isWorkerIdle()) {
                $event->getWorker()->stop();
            }
        });

        $failed = self::doctrineTransport($this->connection, self::FAILED_QUEUE);

        (new Worker([self::FAILED_QUEUE => $failed], $this->bus, $dispatcher, $this->logger))
            ->run(['sleep' => 1000, 'time_limit' => 5])
        ;
    }

    /**
     * `messenger:failed:retry` over the rig's failure queue.
     */
    public function retryCommand(): CommandTester
    {
        $failed = $this->failed;

        return new CommandTester(new FailedMessagesRetryCommand(
            self::FAILED_QUEUE,
            new ServiceLocator([self::FAILED_QUEUE => static fn (): DoctrineTransport => $failed]),
            $this->bus,
            $this->workerDispatcher(),
            $this->logger,
            signals: [],
        ));
    }

    /**
     * @return list<array{step: string, correlationId: string}>
     */
    public function handled(): array
    {
        return $this->handled;
    }

    /**
     * @return list<string>
     */
    public function handledIds(): array
    {
        return \array_column($this->handled, 'correlationId');
    }

    private function handle(CorrelationProbeMessage $message): void
    {
        $this->handled[] = ['step' => $message->step, 'correlationId' => $this->correlation->current()];
        ($this->onHandle)($message, $this->bus);
    }

    private function workerDispatcher(): EventDispatcher
    {
        $dispatcher = new EventDispatcher();

        foreach (self::APPLICATION_EVENTS as $event) {
            foreach ($this->applicationDispatcher->getListeners($event) as $listener) {
                if (!\is_array($listener) || !\is_object($listener[0])) {
                    continue;
                }

                if (!\str_starts_with($listener[0]::class, 'Erpify\\')) {
                    continue;
                }

                $dispatcher->addListener(
                    $event,
                    $listener,
                    (int) $this->applicationDispatcher->getListenerPriority($event, $listener),
                );
            }
        }

        foreach ($this->failureListeners as $failureListener) {
            $dispatcher->addListener(WorkerMessageFailedEvent::class, $failureListener);
        }

        $transport = $this->transport;
        $failed = $this->failed;

        $dispatcher->addSubscriber(new SendFailedMessageForRetryListener(
            new ServiceLocator([
                self::TRANSPORT => static fn (): TransportInterface => $transport,
                self::FAILED_QUEUE => static fn (): DoctrineTransport => $failed,
            ]),
            new ServiceLocator([
                self::TRANSPORT => static fn (): MultiplierRetryStrategy => new MultiplierRetryStrategy(1, 0),
                self::FAILED_QUEUE => static fn (): MultiplierRetryStrategy => new MultiplierRetryStrategy(1, 0),
            ]),
            $this->logger,
        ));
        $dispatcher->addSubscriber(new SendFailedMessageToFailureTransportListener(
            new ServiceLocator([self::TRANSPORT => static fn (): DoctrineTransport => $failed]),
            $this->logger,
        ));

        return $dispatcher;
    }

    private function senders(): SendersLocator
    {
        $transport = $this->transport;

        return new SendersLocator(
            [CorrelationProbeMessage::class => [self::TRANSPORT]],
            new ServiceLocator([self::TRANSPORT => static fn (): TransportInterface => $transport]),
        );
    }
}
