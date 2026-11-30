<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Infrastructure\Security\Fixtures;

use Symfony\Component\PasswordHasher\PasswordHasherInterface;

/**
 * The adapter behind {@see PlantedKeyDerivationPort}, carrying a password hasher only a walk through the port's
 * implementations can find.
 *
 * @internal
 */
final readonly class PlantedKeyDerivationAdapter implements PlantedKeyDerivationPort
{
    public function __construct(public PasswordHasherInterface $hasher)
    {
    }
}
