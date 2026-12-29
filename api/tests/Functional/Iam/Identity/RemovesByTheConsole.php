<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * Runs `identity:membership:remove` as an operator does, over the kernel of the test.
 */
trait RemovesByTheConsole
{
    /**
     * @param array<string, bool> $options
     */
    private function remove(string $personId, ?string $organizationId, array $options = ['--force' => true]): int
    {
        return $this->console()->run([
            'command' => 'identity:membership:remove',
            'userId' => $personId,
            ...$options,
            ...(null === $organizationId ? [] : ['--organization' => $organizationId]),
        ], ['interactive' => false]);
    }

    private function console(): ApplicationTester
    {
        $kernel = self::$kernel;
        $this->assertInstanceOf(KernelInterface::class, $kernel);
        $application = new Application($kernel);
        $application->setAutoExit(false);

        return new ApplicationTester($application);
    }
}
