<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Fixtures;

use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The services of a booted kernel, each by its class and typed as it, for a process no test case runs.
 */
final readonly class TypedServices
{
    public function __construct(private ContainerInterface $services)
    {
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    public function service(string $class): object
    {
        $found = $this->services->get($class);
        \assert($found instanceof $class);

        return $found;
    }
}
