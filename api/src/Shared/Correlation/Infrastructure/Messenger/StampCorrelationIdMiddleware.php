<?php

declare(strict_types=1);

namespace Erpify\Shared\Correlation\Infrastructure\Messenger;

use Erpify\Shared\Correlation\Application\CorrelationContext;
use Override;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\StampInterface;

/**
 * Stamps every envelope that has no {@see CorrelationIdStamp} with the id of the unit of work dispatching
 * it, before it is sent or handled.
 *
 * An envelope that already carries one is left alone, and that is the whole propagation rule: a delivery,
 * a retry and a message brought back from the failure queue all arrive stamped, so they keep the id they
 * were published under. A message a handler dispatches is new, so it takes the id of the delivery being
 * handled — which is its cause's — and the chain shares one id from the request to its last consequence.
 */
final readonly class StampCorrelationIdMiddleware implements MiddlewareInterface
{
    public function __construct(private CorrelationContext $correlation)
    {
    }

    #[Override]
    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        if (!$envelope->last(CorrelationIdStamp::class) instanceof StampInterface) {
            $envelope = $envelope->with(new CorrelationIdStamp($this->correlation->current()));
        }

        return $stack->next()->handle($envelope, $stack);
    }
}
