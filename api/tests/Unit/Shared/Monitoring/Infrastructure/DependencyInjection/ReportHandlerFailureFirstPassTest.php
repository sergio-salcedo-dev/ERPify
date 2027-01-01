<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Monitoring\Infrastructure\DependencyInjection;

use Erpify\Kernel;
use Erpify\Shared\Monitoring\Infrastructure\DependencyInjection\ReportHandlerFailureFirstPass;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Sentry\SentryBundle\DependencyInjection\SentryExtension;
use Sentry\SentryBundle\EventListener\MessengerListener;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\EventListener\SendFailedMessageForRetryListener;
use Symfony\Component\Messenger\EventListener\SendFailedMessageToFailureTransportListener;

/**
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the bundle, the listeners around its own and the kernel
 *
 * @internal
 */
#[CoversClass(ReportHandlerFailureFirstPass::class)]
final class ReportHandlerFailureFirstPassTest extends TestCase
{
    private const string TAG = 'kernel.event_listener';

    #[Test]
    public function theFailureIsReportedOnceBetweenTheRetryDecisionAndTheFailureTransport(): void
    {
        $container = $this->containerOfTheBundle();
        $before = $this->prioritiesOf($container, WorkerMessageHandledEvent::class);

        (new ReportHandlerFailureFirstPass())->process($container);

        $priorities = $this->prioritiesOf($container, WorkerMessageFailedEvent::class);
        $this->assertCount(1, $priorities, 'two listeners would report every failure twice');
        $retry = new SendFailedMessageForRetryListener(new ServiceLocator([]), new ServiceLocator([]));
        $failureTransport = new SendFailedMessageToFailureTransportListener(new ServiceLocator([]));
        $this->assertLessThan($this->priorityOf($retry), $priorities[0]);
        $this->assertGreaterThan($this->priorityOf($failureTransport), $priorities[0]);
        $this->assertSame($before, $this->prioritiesOf($container, WorkerMessageHandledEvent::class));
    }

    /**
     * The bundle is not loaded under `test`, so no container compiled here shows that the pass ran.
     */
    #[Test]
    public function theKernelRegistersIt(): void
    {
        $container = new ContainerBuilder();

        (new ReflectionMethod(Kernel::class, 'build'))->invoke(new Kernel('test', false), $container);

        $passes = \array_map(
            static fn (object $pass): string => $pass::class,
            $container->getCompilerPassConfig()->getBeforeOptimizationPasses(),
        );
        $this->assertContains(ReportHandlerFailureFirstPass::class, $passes);
    }

    #[Test]
    public function aContainerWithoutTheBundleIsLeftAlone(): void
    {
        $container = new ContainerBuilder();

        (new ReportHandlerFailureFirstPass())->process($container);

        $this->assertFalse($container->hasDefinition(MessengerListener::class));
    }

    #[Test]
    public function aBundleThatListensInAnotherWayFailsTheBuild(): void
    {
        $container = $this->containerOfTheBundle();
        $container->getDefinition(MessengerListener::class)->clearTag(self::TAG);

        $this->expectException(LogicException::class);

        (new ReportHandlerFailureFirstPass())->process($container);
    }

    private function containerOfTheBundle(): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.cache_dir', '/tmp');
        $container->setParameter('kernel.build_dir', '/tmp');
        $container->setParameter('kernel.project_dir', '/app');
        $container->setParameter('kernel.environment', 'prod');
        $container->setParameter('env(SENTRY_RELEASE)', '');
        (new SentryExtension())->load([['messenger' => ['enabled' => true]]], $container);

        return $container;
    }

    private function priorityOf(
        SendFailedMessageForRetryListener|SendFailedMessageToFailureTransportListener $listener,
    ): ?int {
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber($listener);

        return $dispatcher->getListenerPriority(WorkerMessageFailedEvent::class, [$listener, 'onMessageFailed']);
    }

    /**
     * @return list<mixed>
     */
    private function prioritiesOf(ContainerBuilder $container, string $event): array
    {
        /** @var list<array<string, mixed>> $listeners */
        $listeners = $container->getDefinition(MessengerListener::class)->getTag(self::TAG);

        return \array_values(\array_map(
            static fn (array $listener): mixed => $listener['priority'] ?? 0,
            \array_filter($listeners, static fn (array $listener): bool => $event === ($listener['event'] ?? null)),
        ));
    }
}
