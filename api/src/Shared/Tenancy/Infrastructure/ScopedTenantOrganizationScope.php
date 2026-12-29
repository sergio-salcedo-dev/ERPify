<?php

declare(strict_types=1);

namespace Erpify\Shared\Tenancy\Infrastructure;

use Erpify\Shared\Tenancy\Application\OrganizationScope;
use Erpify\Shared\Uuid\Domain\Uuid;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/** {@link OrganizationScope} over the one slot {@see ScopedTenantContext} holds. */
#[AsAlias(OrganizationScope::class)]
final readonly class ScopedTenantOrganizationScope implements OrganizationScope
{
    public function __construct(private ScopedTenantContext $context)
    {
    }

    #[Override]
    public function within(string $organizationId, callable $work): mixed
    {
        Uuid::ensure($organizationId);

        $outer = $this->context->organizationIdIfAny();
        $this->context->enter($organizationId);

        try {
            return $work();
        } finally {
            $this->context->enter($outer);
        }
    }
}
