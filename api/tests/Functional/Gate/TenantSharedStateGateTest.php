<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Gate;

use Erpify\Iam\Identity\Infrastructure\Security\CanonicalLoginRateLimiter;
use Erpify\Iam\Invitation\Infrastructure\Security\InvitationCreateThrottle;
use Erpify\Shared\Audit\Infrastructure\Messenger\Maintenance\AuditLogMaintenanceSchedule;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Tenancy\Infrastructure\Registry\TenancyRegistry;
use Erpify\Tests\Support\ApiSourceFiles;
use Erpify\Tests\Support\DumpedContainer;
use Erpify\Tests\Support\SharedStateRules;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\RateLimiter\CompoundRateLimiterFactory;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * Whatever outlives a request and no policy of an organization holds: each rate limiter, each cache the application
 * reads and each static of its code is a line of `api/.tenant-shared-state`, whose header says what a green proves and
 * what not.
 *
 * @internal
 */
#[CoversNothing]
final class TenantSharedStateGateTest extends KernelTestCase
{
    /** Its package is not installed, so no service can be one: the name is here for the day it is. */
    private const string PSR_16 = 'Psr\SimpleCache\CacheInterface';

    #[Test]
    public function everyLimiterCacheAndStaticIsClassifiedAsItIsKeyed(): void
    {
        $this->assertSame([], SharedStateRules::violations(
            TenancyRegistry::read(\dirname(__DIR__, 3) . '/.tenant-shared-state'),
            $this->universe(),
        ));
    }

    /** A universe that lost a kind would leave its lines stale, and one that lost its holders would check nothing. */
    #[Test]
    public function theUniverseHoldsEachKindAndWhoReachesIt(): void
    {
        $universe = $this->universe();

        $this->assertSame(
            [InvitationCreateThrottle::class],
            $universe['limiter.invitation_create_per_address'] ?? null,
        );
        $this->assertSame([CanonicalLoginRateLimiter::class], $universe['limiter.login_local'] ?? null);
        $this->assertContains(AuditLogMaintenanceSchedule::class, $universe['cache.scheduler_checkpoint'] ?? []);
        $this->assertArrayHasKey(SystemClock::class . '::$clock', $universe);
    }

    /**
     * @return array<string, list<string>> by member, the classes of the application that reach it
     */
    private function universe(): array
    {
        self::bootKernel(['debug' => true]);
        $container = DumpedContainer::at(self::getContainer()->getParameter('debug.container.dump'));
        $universe = [];

        foreach ([RateLimiterFactory::class, CompoundRateLimiterFactory::class] as $class) {
            foreach ($container->servicesOf($class) as $limiter) {
                $universe[$limiter] = $container->holdersOf($limiter);
            }
        }

        // The framework's own pools hold what it compiled, and nothing of the application reaches them.
        $universe += $container->heldServicesOf([
            CacheItemPoolInterface::class,
            CacheInterface::class,
            self::PSR_16,
        ]);

        foreach ($this->statics() as $static) {
            $universe[$static] = [\explode('::', $static, 2)[0]];
        }

        return $universe;
    }

    /**
     * @return iterable<string>
     */
    private function statics(): iterable
    {
        $prefix = \strlen(ApiSourceFiles::root()) + 1;

        foreach (ApiSourceFiles::phpFiles() as $file) {
            $class = 'Erpify\\' . \str_replace('/', '\\', \substr($file->getPathname(), $prefix, -4));

            if (\class_exists($class) || \trait_exists($class) || \enum_exists($class)) {
                yield from SharedStateRules::staticsOf($class);
            }
        }
    }
}
