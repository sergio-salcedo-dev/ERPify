<?php

declare(strict_types=1);

namespace Erpify\Shared\Monitoring\Infrastructure\DependencyInjection;

use LogicException;
use Override;
use Sentry\SentryBundle\EventListener\MessengerListener;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;

/**
 * Reports a handler's exception to Sentry before Messenger moves the message to the failure transport.
 *
 * The bundle listens at -128 and Messenger writes to `failed` at -100. When that write throws, the listeners after it
 * never run: Sentry is told about the transport and never about the handler, and
 * {@see \Erpify\Shared\Monitoring\Infrastructure\Sentry\SentryEventFilter} may drop the transport's exception as worker
 * teardown.
 *
 * It also ends the message's Sentry context before the failure transport writes and before the scheduler's check-in
 * closes. Enabling `enable_logs` or the bundle's `scheduler` option would leave both outside that context.
 */
final readonly class ReportHandlerFailureFirstPass implements CompilerPassInterface
{
    /** After Messenger decides on the retry, at 100, because the report says whether there is one. */
    private const int PRIORITY = 50;

    private const string TAG = 'kernel.event_listener';

    #[Override]
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(MessengerListener::class)) {
            return;
        }

        $definition = $container->getDefinition(MessengerListener::class);

        /** @var list<array<string, mixed>> $listeners */
        $listeners = $definition->getTag(self::TAG);
        $moved = false;

        foreach ($listeners as $index => $listener) {
            if (WorkerMessageFailedEvent::class === ($listener['event'] ?? null)) {
                $listeners[$index]['priority'] = self::PRIORITY;
                $moved = true;
            }
        }

        if (!$moved) {
            throw new LogicException('The Sentry bundle no longer listens to a failed message through this tag.');
        }

        $definition->clearTag(self::TAG);

        foreach ($listeners as $listener) {
            $definition->addTag(self::TAG, $listener);
        }
    }
}
