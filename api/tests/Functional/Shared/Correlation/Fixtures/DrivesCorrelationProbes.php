<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Correlation\Fixtures;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Shared\Correlation\Application\CorrelationContext;
use Erpify\Shared\Correlation\Infrastructure\Monolog\CorrelationIdProcessor;
use Erpify\Shared\Http\Infrastructure\CorrelationIdListener;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Monolog\Logger;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * What a case needs to drive a {@see CorrelationProbeRig} against the booted kernel: the rig itself, a
 * request scope to publish from, and the queue rows of a killed run cleared on the way in and out.
 *
 * @phpstan-require-extends \Symfony\Bundle\FrameworkBundle\Test\KernelTestCase
 *
 * @internal
 */
trait DrivesCorrelationProbes
{
    use ResolvesContainerServices;

    private Connection $connection;

    private CorrelationContext $correlation;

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
     * @param list<MiddlewareInterface>                                 $ahead
     */
    private function rig(string $transport, ?Closure $onHandle = null, array $ahead = []): CorrelationProbeRig
    {
        return new CorrelationProbeRig(
            $this->transport($transport),
            $this->correlation,
            $this->applicationDispatcher(),
            $this->connection,
            $this->correlationProcessorsOf('monolog.logger.messenger'),
            $onHandle ?? static function (): void {
            },
            $ahead,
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
