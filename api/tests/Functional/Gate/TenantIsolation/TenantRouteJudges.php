<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Gate\TenantIsolation;

use Erpify\Tests\Support\TenantRouteProbe;

/**
 * The probe that judges each clause of one route.
 *
 * @internal
 */
final readonly class TenantRouteJudges
{
    /** One for the whole route: a clause goes on with the pages another one walked. */
    private CollectionProbe $collection;

    public function __construct(private TenantExchange $exchange)
    {
        $this->collection = new CollectionProbe($exchange);
    }

    /**
     * @return list<string> what the route gives away
     */
    public function violations(string $route, TenantRouteProbe $probe): array
    {
        $judge = match ($probe->kind) {
            TenantRouteProbe::COLLECTION, TenantRouteProbe::COUNT, TenantRouteProbe::CURSOR => $this->collection,
            TenantRouteProbe::ACCEPTS => new HeldValueProbe($this->exchange),
            TenantRouteProbe::METHOD => new OwnRowsProbe($this->exchange),
            default => new ForeignIdProbe($this->exchange),
        };

        return \iterator_to_array($judge->violations($route, $probe), false);
    }
}
