<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Tenancy;

use Closure;
use Doctrine\DBAL\Connection;
use Erpify\Backoffice\Bank\Domain\Event\BankCreatedDomainEvent;
use Erpify\Backoffice\Bank\Domain\Event\BankSnapshot;
use Erpify\Documents\Document\Infrastructure\Messenger\ScanDocumentMessage;
use Erpify\Shared\Tenancy\Infrastructure\Messenger\RefuseTenantlessDeliveryMiddleware;
use Erpify\Shared\Tenancy\Infrastructure\Messenger\StampTenantMiddleware;
use Erpify\Shared\Tenancy\Infrastructure\Messenger\TenantlessRefusal;
use Erpify\Shared\Tenancy\Infrastructure\Messenger\TenantStamp;
use Erpify\Shared\Tenancy\Infrastructure\Messenger\TenantWorkerDeliveryListener;
use Erpify\Shared\Tenancy\Infrastructure\Monolog\OrganizationIdProcessor;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\Shared\Correlation\Fixtures\CorrelationProbeMessage;
use Erpify\Tests\Functional\Shared\Correlation\Fixtures\CorrelationProbeRig;
use Erpify\Tests\Functional\Shared\Correlation\Fixtures\DrivesCorrelationProbes;
use Erpify\Tests\Functional\Shared\Tenancy\Fixtures\TenantBoundProbeHandler;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * One organization followed across the queue: a message published under it is handled under it, through a real
 * worker, a retry and the failure queue, and the next message inherits nothing from it.
 *
 * The rig is the correlation id's, with the tenant middleware ahead of its own; the worker's listeners come from
 * the container, so an unregistered one is one this case never runs. That the default bus runs both middleware
 * is asked of the bus itself.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 * @SuppressWarnings("PHPMD.TooManyPublicMethods")
 */
#[CoversClass(ScopedTenantContext::class)]
#[CoversClass(StampTenantMiddleware::class)]
#[CoversClass(RefuseTenantlessDeliveryMiddleware::class)]
#[CoversClass(TenantlessRefusal::class)]
#[CoversClass(TenantWorkerDeliveryListener::class)]
final class TenantStampPropagationFunctionalTest extends KernelTestCase
{
    use DrivesCorrelationProbes;

    private const string ORGANIZATION = '019877c2-3b4c-7dae-8f41-3c4d5e6f7a8b';

    /**
     * @var array<string, list<string|null>>
     */
    private array $seen = [];

    #[Before]
    protected function forgetWhatWasSeen(): void
    {
        $this->seen = [];
    }

    #[Test]
    #[DataProvider('transports')]
    public function aMessageIsHandledUnderTheOrganizationThatPublishedItAndTheNextOneUnderNone(string $transport): void
    {
        $rig = $this->tenantRig($transport);

        $this->publishUnder(self::ORGANIZATION, $rig, 'of-an-organization');
        $rig->consume(1);
        $this->assertNull($this->tenant()->organizationIdIfAny(), 'the worker kept a delivery it had finished with');

        $this->publishUnder(null, $rig, 'of-none');
        $rig->consume(1);

        $this->assertSame(['of-an-organization' => [self::ORGANIZATION], 'of-none' => [null]], $this->seen);
    }

    #[Test]
    #[DataProvider('transports')]
    public function twoMessagesOfOneWorkerRunDoNotShareAnOrganization(string $transport): void
    {
        $rig = $this->tenantRig($transport);

        $this->publishUnder(self::ORGANIZATION, $rig, 'of-an-organization');
        $this->publishUnder(null, $rig, 'of-none');
        $rig->consume(2);

        $this->assertSame(['of-an-organization' => [self::ORGANIZATION], 'of-none' => [null]], $this->seen);
    }

    #[Test]
    #[DataProvider('transports')]
    public function aMessageAHandlerPublishesBelongsToTheOrganizationOfItsCause(string $transport): void
    {
        $rig = $this->tenantRig($transport, static function (CorrelationProbeMessage $message, MessageBus $bus): void {
            if ('cause' === $message->step) {
                $bus->dispatch(new CorrelationProbeMessage('consequence'));
            }
        });

        $this->publishUnder(self::ORGANIZATION, $rig, 'cause');
        $rig->consume(2);

        $this->assertSame(['cause' => [self::ORGANIZATION], 'consequence' => [self::ORGANIZATION]], $this->seen);
    }

    #[Test]
    #[DataProvider('transports')]
    public function aRetryAndARedeliveryFromTheFailureQueueKeepTheOrganization(string $transport): void
    {
        $rig = $this->tenantRig($transport, static function (): never {
            throw new RuntimeException('the handler failed');
        });

        $this->publishUnder(self::ORGANIZATION, $rig, 'failing');
        $rig->consume(2);
        $this->assertCount(1, $rig->deadLetters()->entries(), 'the message did not reach the failure queue');

        $rig->consume(1, $rig->failedTransport());

        $this->assertSame(
            ['failing' => [self::ORGANIZATION, self::ORGANIZATION, self::ORGANIZATION]],
            $this->seen,
            'the first attempt, its retry and the redelivery',
        );
    }

    #[Test]
    #[DataProvider('transports')]
    public function aTenantBoundHandlerThatReceivesNoStampSendsTheMessageToTheFailureQueueAtOnce(
        string $transport,
    ): void {
        $rig = $this->tenantRig($transport, handler: new TenantBoundProbeHandler());

        $this->publishUnder(null, $rig, 'of-none');
        $rig->consume(1);

        $this->assertSame([], $this->seen, 'the message was handled');
        $this->assertCount(1, $rig->deadLetters()->entries(), 'the refusal was retried or lost');

        $this->publishUnder(self::ORGANIZATION, $rig, 'of-an-organization');
        $rig->consume(1);

        $this->assertSame(['of-an-organization' => [self::ORGANIZATION]], $this->seen);
    }

    #[Test]
    #[DataProvider('transports')]
    public function aStampThatIsNotAnIdCountsAsNone(string $transport): void
    {
        $rig = $this->tenantRig($transport);

        $rig->transport()->send(new Envelope(new CorrelationProbeMessage('edited'), [new TenantStamp('not-an-id')]));
        $rig->consume(1);

        $this->assertSame(['edited' => [null]], $this->seen);
    }

    /**
     * What the database holds rows to follows the message too, whether the one before ended well or threw.
     */
    #[Test]
    #[DataProvider('transports')]
    public function theDatabaseIsToldTheOrganizationOfEachMessageAndNobodyForOneOfNone(string $transport): void
    {
        $other = Uuid::generate();
        $told = [];
        $rig = $this->tenantRig($transport, function (CorrelationProbeMessage $message) use (&$told): void {
            $told[$message->step] = $this->connection->fetchOne('SELECT current_organization()');

            if ('failing' === $message->step) {
                throw new UnrecoverableMessageHandlingException('the handler failed');
            }
        });

        // One at a time: the clock of the suite stands still, and the queue promises no order between messages of the
        // same instant.
        $this->publishUnder(self::ORGANIZATION, $rig, 'handled');
        $rig->consume(1);
        $this->publishUnder(null, $rig, 'of-none');
        $rig->consume(1);
        $this->publishUnder($other, $rig, 'failing');
        $rig->consume(1);
        $this->publishUnder(null, $rig, 'of-none-after-a-failure');
        $rig->consume(1);

        $this->assertSame([
            'handled' => self::ORGANIZATION,
            'of-none' => null,
            'failing' => $other,
            'of-none-after-a-failure' => null,
        ], $told);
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
    public function aRecordOfTheApplicationsOwnLoggerNamesTheOrganizationOfTheDelivery(): void
    {
        $logger = self::getContainer()->get('monolog.logger.messenger');
        $this->assertInstanceOf(Logger::class, $logger);
        $records = new TestHandler();
        $logger->pushHandler($records);
        $rig = $this->tenantRig(
            'in-memory',
            static function (CorrelationProbeMessage $message) use ($logger): void {
                $logger->info($message->step);
            },
        );

        try {
            $this->publishUnder(self::ORGANIZATION, $rig, 'of-an-organization');
            $this->publishUnder(null, $rig, 'of-none');
            $rig->consume(2);
        } finally {
            $logger->popHandler();
        }

        $this->assertSame(
            [self::ORGANIZATION, null],
            \array_map(
                static fn (LogRecord $record): mixed => $record->extra[OrganizationIdProcessor::EXTRA_KEY] ?? null,
                $records->getRecords(),
            ),
        );
    }

    #[Test]
    public function theDefaultBusStampsWhatItQueues(): void
    {
        $async = self::getContainer()->get('messenger.transport.async');
        $this->assertInstanceOf(InMemoryTransport::class, $async);
        $bus = $this->defaultBus();

        $this->connection->beginTransaction();

        try {
            $this->under(
                self::ORGANIZATION,
                static fn (): Envelope => $bus->dispatch(new ScanDocumentMessage(Uuid::generate())),
            );
        } finally {
            $this->connection->rollBack();
        }

        $this->assertSame([self::ORGANIZATION], \array_values(\array_map(
            static fn (Envelope $envelope): ?string => $envelope->last(TenantStamp::class)?->organizationId,
            $async->getSent(),
        )));
    }

    #[Test]
    public function theDefaultBusRefusesATenantlessDeliveryOfABankEvent(): void
    {
        $instant = '2017-03-08T14:22:37+00:00';
        $event = (new BankCreatedDomainEvent(Uuid::generate(), new BankSnapshot('Banco', 'BNC', $instant, $instant)))
            ->ofOrganization(self::ORGANIZATION)
        ;

        $connection = self::getContainer()->get(Connection::class);
        $this->assertInstanceOf(Connection::class, $connection);
        $connection->beginTransaction();

        $this->expectException(UnrecoverableMessageHandlingException::class);

        try {
            $this->defaultBus()->dispatch(new Envelope($event, [new ReceivedStamp('async')]));
        } finally {
            $connection->rollBack();
        }
    }

    /** Behind everything it published before, whatever the second each was published in. */
    private function publishUnder(?string $organizationId, CorrelationProbeRig $rig, string $step): void
    {
        CorrelationProbeRig::moveQueuedAhead($this->connection);
        $this->under(
            $organizationId,
            static fn (): Envelope => $rig->bus()->dispatch(new CorrelationProbeMessage($step)),
        );
    }

    private function under(?string $organizationId, Closure $act): void
    {
        $this->tenant()->enter($organizationId);

        try {
            $act();
        } finally {
            $this->tenant()->leave();
        }
    }

    /**
     * @param (Closure(CorrelationProbeMessage, MessageBus): void)|null $onHandle
     */
    private function tenantRig(
        string $transport,
        ?Closure $onHandle = null,
        ?TenantBoundProbeHandler $handler = null,
    ): CorrelationProbeRig {
        $tenant = $this->tenant();
        $declared = new HandlersLocator(
            $handler instanceof TenantBoundProbeHandler ? [CorrelationProbeMessage::class => [$handler]] : [],
        );

        return $this->rig(
            $transport,
            function (CorrelationProbeMessage $message, MessageBus $bus) use ($onHandle, $tenant): void {
                $this->seen[$message->step][] = $tenant->organizationIdIfAny();

                if ($onHandle instanceof Closure) {
                    $onHandle($message, $bus);
                }
            },
            [new StampTenantMiddleware($tenant), new RefuseTenantlessDeliveryMiddleware($tenant, $declared)],
        );
    }

    private function tenant(): ScopedTenantContext
    {
        return $this->service(ScopedTenantContext::class);
    }

    private function defaultBus(): MessageBusInterface
    {
        $bus = self::getContainer()->get('messenger.bus.default');
        $this->assertInstanceOf(MessageBusInterface::class, $bus);

        return $bus;
    }
}
