<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Tenancy\Fixtures;

use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Records the organization in context when a request reaches its controller and again in its terminate phase,
 * which no test can observe from outside the kernel. Registered in the test container only; it deliberately
 * survives the service reset between the requests a case compares.
 *
 * @internal
 */
final class RequestPhaseTenantProbe
{
    /**
     * @var list<string|null>
     */
    public array $atController = [];

    /**
     * @var list<string|null>
     */
    public array $atTerminate = [];

    public function __construct(private readonly ScopedTenantContext $tenant)
    {
    }

    #[AsEventListener(event: KernelEvents::CONTROLLER)]
    public function onController(): void
    {
        $this->atController[] = $this->tenant->organizationIdIfAny();
    }

    #[AsEventListener(event: KernelEvents::TERMINATE)]
    public function onTerminate(): void
    {
        $this->atTerminate[] = $this->tenant->organizationIdIfAny();
    }
}
