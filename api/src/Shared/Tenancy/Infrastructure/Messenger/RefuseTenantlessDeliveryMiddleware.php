<?php

declare(strict_types=1);

namespace Erpify\Shared\Tenancy\Infrastructure\Messenger;

use Erpify\Shared\Event\Domain\OrganizationDomainEvent;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Override;
use ReflectionClass;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Handler\HandlerDescriptor;
use Symfony\Component\Messenger\Handler\HandlersLocatorInterface;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\StampInterface;

/**
 * Refuses a delivery that names no organization when one of its handlers is {@see TenantBound}, and an event of an
 * organization that does not say which, whoever handles it: a release that did not record it queued the message, and
 * the event log would refuse it in a way that loses the message.
 *
 * The refusal is unrecoverable, so the message goes to the failure queue on the first attempt: nothing a retry
 * does gives it an organization. A replay from the failure queue is refused as recoverable instead, because
 * Messenger deletes a message that fails there for good: it goes back to the queue it came from, out of sight
 * for {@see TenantlessRefusal::REPLAY_DELAY_MS} so that a command or a worker emptying that queue ends rather than
 * meeting it again.
 *
 * The refusal covers the whole message and not the one handler, because running the others first and failing
 * afterwards would leave a dead letter whose effects half happened.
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
        if ($envelope->last(ReceivedStamp::class) instanceof StampInterface) {
            $this->refuseAnEventOfNobody($envelope);

            if (null === $this->tenant->organizationIdIfAny()) {
                $this->refuseWhenTenantBound($envelope);
            }
        }

        return $stack->next()->handle($envelope, $stack);
    }

    private function refuseAnEventOfNobody(Envelope $envelope): void
    {
        $event = $envelope->getMessage();

        if ($event instanceof OrganizationDomainEvent && !$event->namesAnOrganization()) {
            throw TenantlessRefusal::of(
                $envelope,
                \sprintf('Refusing %s: the event names no organization.', $event::class),
            );
        }
    }

    private function refuseWhenTenantBound(Envelope $envelope): void
    {
        foreach ($this->handlers->getHandlers($envelope) as $handler) {
            $class = self::classOf($handler);

            if (null === $class || [] === (new ReflectionClass($class))->getAttributes(TenantBound::class)) {
                continue;
            }

            throw TenantlessRefusal::of($envelope, \sprintf(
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
