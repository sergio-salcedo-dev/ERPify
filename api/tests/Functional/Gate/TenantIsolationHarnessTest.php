<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Gate;

use Erpify\Tests\Functional\Gate\TenantIsolation\CollectionProbe;
use Erpify\Tests\Functional\Gate\TenantIsolation\ForeignIdProbe;
use Erpify\Tests\Functional\Gate\TenantIsolation\HeldValueProbe;
use Erpify\Tests\Functional\Gate\TenantIsolation\OwnRowsProbe;
use Erpify\Tests\Functional\Gate\TenantIsolation\TenantExchange;
use Erpify\Tests\Support\TenancyDeclaration;
use Erpify\Tests\Support\TenancyRegistry;
use Erpify\Tests\Support\TenantRouteProbe;
use Erpify\Tests\Support\TenantRouteRules;
use Generator;
use LogicException;
use Override;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Two organizations over real Postgres, and for each route of `api/.tenant-isolation-policy` every probe its line
 * names: one organization's session, the other's data.
 *
 * A probe first sends the very request it is about to judge as the organization that owns what it names, and that
 * request has to succeed: an answer that reveals nothing because the request was never good proves nothing.
 *
 * A line owed to a story runs the same probes and at least one of them must still fail: the probes are shown able
 * to fail on every run, and the day a route becomes isolated is the day its line has to say so. One rather than all,
 * because a line may owe its last probe to one story and have had another settled by an earlier one.
 *
 * @internal
 */
#[CoversNothing]
final class TenantIsolationHarnessTest extends WebTestCase
{
    private TenantExchange $exchange;

    #[Override]
    protected function setUp(): void
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->exchange = new TenantExchange($client, self::getContainer(), self::registry());
    }

    protected function tearDown(): void
    {
        $this->exchange->forget();
        parent::tearDown();
    }

    #[DataProvider('provideAnIsolatedRouteGivesNothingAwayCases')]
    #[Test]
    public function anIsolatedRouteGivesNothingAway(string $route): void
    {
        $violations = [];

        foreach ($this->probesOf($route) as $probe) {
            $this->exchange->seed();
            $violations = [...$violations, ...\iterator_to_array($this->violations($route, $probe), false)];
        }

        $this->assertSame([], $violations, \sprintf("%s\n  %s", $route, \implode("\n  ", $violations)));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAnIsolatedRouteGivesNothingAwayCases(): iterable
    {
        yield from self::probedRoutes(owed: false);
    }

    #[DataProvider('provideAnOwedRouteStillGivesSomethingAwayCases')]
    #[Test]
    public function anOwedRouteStillGivesSomethingAway(string $route): void
    {
        $failing = 0;

        foreach ($this->probesOf($route) as $probe) {
            $this->exchange->seed();
            // The first violation is enough, and reading no further keeps a route not isolated yet cheap to probe.
            $failing += (int) $this->violations($route, $probe)->valid();
        }

        $this->assertGreaterThan(0, $failing, \sprintf(
            '%s passes every probe of its line, so it is isolated: remove `unscoped until` from the line.',
            $route,
        ));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAnOwedRouteStillGivesSomethingAwayCases(): iterable
    {
        yield from self::probedRoutes(owed: true);
    }

    /**
     * @return iterable<string, array{string}>
     */
    private static function probedRoutes(bool $owed): iterable
    {
        foreach (self::registry() as $route => $declaration) {
            if ($declaration->isOwed() === $owed && [] !== TenantRouteRules::probes($declaration)) {
                yield $route => [$route];
            }
        }
    }

    /**
     * @return list<TenantRouteProbe>
     */
    private function probesOf(string $route): array
    {
        $declaration = self::registry()[$route] ?? throw new LogicException($route . ' has no line.');

        return \array_values(\array_filter(
            TenantRouteRules::probes($declaration),
            static fn (TenantRouteProbe $probe): bool => TenantRouteProbe::FIXED !== $probe->kind,
        ));
    }

    /**
     * @return array<string, TenancyDeclaration>
     */
    private static function registry(): array
    {
        return TenancyRegistry::read(\dirname(__DIR__, 3) . '/.tenant-isolation-policy');
    }

    /**
     * @return Generator<int, string> what the route gives away
     */
    private function violations(string $route, TenantRouteProbe $probe): Generator
    {
        $judge = match ($probe->kind) {
            TenantRouteProbe::PATH, TenantRouteProbe::BODY => new ForeignIdProbe($this->exchange),
            TenantRouteProbe::COLLECTION => new CollectionProbe($this->exchange),
            TenantRouteProbe::ACCEPTS => new HeldValueProbe($this->exchange),
            default => new OwnRowsProbe($this->exchange),
        };

        return $judge->violations($route, $probe);
    }
}
