<?php

declare(strict_types=1);

namespace Erpify\Shared\Tenancy\Infrastructure\Messenger;

use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Override;
use ReflectionClass;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Messenger\Handler\HandlerDescriptor;
use Symfony\Component\Messenger\Handler\HandlersLocatorInterface;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\StampInterface;

/**
 * Refuses a delivery that names no organization when one of its handlers is {@see TenantBound}.
 *
 * The refusal is unrecoverable, so the message goes to the failure queue on the first attempt: nothing a retry
 * does gives it an organization. It covers the whole message and not the one handler, because running the
 * others first and failing afterwards would leave a dead letter whose effects half happened.
 *
 * Only a received message is held to it. One handled in process runs inside its publisher's unit of work, has
 * no failure queue to go to, and meets {@see \Erpify\Shared\Tenancy\Application\TenantContext} on its own.
 */
final readonly class RefuseTenantlessDeliveryMiddleware implements MiddlewareInterface
{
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

            throw new UnrecoverableMessageHandlingException(\sprintf(
                'Refusing %s: it names no organization and %s acts for one.',
                $envelope->getMessage()::class,
                $class,
            ));
        }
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
