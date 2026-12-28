<?php

declare(strict_types=1);

namespace Erpify\Shared\Tenancy\Infrastructure\Messenger;

use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Override;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\StampInterface;

/**
 * Stamps an envelope that has no {@see TenantStamp} with the organization of the unit of work dispatching it,
 * before it is sent or handled. Work that acts for no organization stamps nothing.
 *
 * An envelope that already carries one is left alone: a delivery, a retry and a message brought back from the
 * failure queue keep the organization they were published under, and a message a handler dispatches takes the
 * one of the delivery being handled.
 */
final readonly class StampTenantMiddleware implements MiddlewareInterface
{
    public function __construct(private ScopedTenantContext $tenant)
    {
    }

    #[Override]
    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        $organizationId = $this->tenant->organizationIdIfAny();

        if (null !== $organizationId && !$envelope->last(TenantStamp::class) instanceof StampInterface) {
            $envelope = $envelope->with(new TenantStamp($organizationId));
        }

        return $stack->next()->handle($envelope, $stack);
    }
}
