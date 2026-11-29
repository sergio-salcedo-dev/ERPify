<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Infrastructure\Security\Fixtures;

/**
 * A root that names only the port, so the carrier behind it is reachable through the port's implementation alone.
 *
 * @internal
 */
final readonly class PlantedKeyDerivationGate
{
    public function __construct(public PlantedKeyDerivationPort $port)
    {
    }
}
