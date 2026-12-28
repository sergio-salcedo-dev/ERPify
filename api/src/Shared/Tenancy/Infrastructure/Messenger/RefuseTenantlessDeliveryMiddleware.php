<?php

declare(strict_types=1);

namespace Erpify\Shared\Tenancy\Infrastructure\Messenger;

use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Override;
use ReflectionClass;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\Handler\HandlerDescriptor;
use Symfony\Component\Messenger\Handler\HandlersLocatorInterface;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Stamp\StampInterface;

/**
 * Refuses a delivery that names no organization when one of its handlers is {@see TenantBound}.
 *
 * The refusal is unrecoverable, so the message goes to the failure queue on the first attempt: nothing a retry
 * does gives it an organization. A replay from the failure queue is refused as recoverable instead, because
 * Messenger deletes a message that fails there for good: it goes back to the queue it came from, out of sight
 * for {@see REPLAY_DELAY_MS} so that a command or a worker emptying that queue ends rather than meeting it again.
 *
 * The refusal covers the whole message and not the one handler, because running the others first and failing
 * afterwards would leave a dead letter whose effects half happened.
 *
 * Only a received message is held to it. One handled in process runs inside its publisher's unit of work, has
 * no failure queue to go to, and meets {@see \Erpify\Shared\Tenancy\Application\TenantContext} on its own.
 */
final readonly class RefuseTenantlessDeliveryMiddleware implements MiddlewareInterface
{
    public const int REPLAY_DELAY_MS = 60_000;

    public function __construct(
        private ScopedTenantContext $tenant,
        #[Autowire(service: 'messenger.bus.default.messenger.handlers_locator')]
        private HandlersLocatorInterface $handlers,
    ) {
    }

    #[Override]
    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        if (
            $envelope->last(ReceivedStamp::class) instanceof StampInterface
            && null === $this->tenant->organizationIdIfAny()
        ) {
            $this->refuseWhenTenantBound($envelope);
        }

        return $stack->next()->handle($envelope, $stack);
    }

    private function refuseWhenTenantBound(Envelope $envelope): void
    {
        foreach ($this->handlers->getHandlers($envelope) as $handler) {
            $class = self::classOf($handler);

            if (null === $class || [] === (new ReflectionClass($class))->getAttributes(TenantBound::class)) {
                continue;
            }

            $refusal = \sprintf(
                'Refusing %s: it names no organization and %s acts for one.',
                $envelope->getMessage()::class,
                $class,
            );

            throw self::isReplay($envelope)
                ? new RecoverableMessageHandlingException($refusal, retryDelay: self::REPLAY_DELAY_MS)
                : new UnrecoverableMessageHandlingException($refusal);
        }
    }

    /**
     * Whether the failure queue delivered it: the envelope then names the transport it failed on, and was
     * received from another. Every received stamp counts and not the last, because Messenger adds one naming the
     * original transport before this runs. A message re-dispatched to its own transport names none it failed on.
     */
    private static function isReplay(Envelope $envelope): bool
    {
        $failedOn = $envelope->last(SentToFailureTransportStamp::class)?->getOriginalReceiverName();

        return null !== $failedOn && \array_any(
            $envelope->all(ReceivedStamp::class),
            static fn (ReceivedStamp $received): bool => $received->getTransportName() !== $failedOn,
        );
    }

    /**
     * @return class-string|null `null` for a handler that is a bare closure and so carries no declaration
     */
    private static function classOf(HandlerDescriptor $handler): ?string
    {
        $class = \explode('::', $handler->getName(), 2)[0];

        return \class_exists($class) && 'Closure' !== $class ? $class : null;
    }
}
