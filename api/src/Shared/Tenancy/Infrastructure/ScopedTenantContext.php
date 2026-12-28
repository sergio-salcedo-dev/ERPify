<?php

declare(strict_types=1);

namespace Erpify\Shared\Tenancy\Infrastructure;

use Erpify\Shared\Tenancy\Application\TenantContext;
use Erpify\Shared\Tenancy\Application\TenantNotInContext;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Contracts\Service\ResetInterface;

/**
 * {@link TenantContext} over one slot, which the listener of each kind of entry point opens and closes: the
 * request's from the session it was admitted with, the command's from its option, the delivery's from the
 * message's stamp.
 *
 * One slot and not one per kind, because a process runs one unit of work at a time and a fallback from one kind
 * to another is precisely the leak this class exists to prevent: {@see enter()} REPLACES whatever was there,
 * and a unit of work that carries no organization enters with `null`, so it can never read the previous one's.
 *
 * Both processes that outlive a unit of work also clear it on their own: the kernel resets services before
 * each request it serves in worker mode, and the consumer after each message.
 */
#[AsAlias(TenantContext::class)]
final class ScopedTenantContext implements TenantContext, ResetInterface
{
    private ?string $organizationId = null;

    #[Override]
    public function organizationId(): string
    {
        return $this->organizationId ?? throw new TenantNotInContext();
    }

    /**
     * The same answer for the plumbing that reports or forwards the tenant and has to work without one: the
     * stamp, the log field, the error tag. Whatever acts on an organization's data reads the port.
     */
    public function organizationIdIfAny(): ?string
    {
        return $this->organizationId;
    }

    public function enter(?string $organizationId): void
    {
        $this->organizationId = $organizationId;
    }

    public function leave(): void
    {
        $this->organizationId = null;
    }

    #[Override]
    public function reset(): void
    {
        $this->leave();
    }
}
