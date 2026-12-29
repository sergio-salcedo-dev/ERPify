<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Gate;

use Erpify\Shared\Tenancy\Infrastructure\Registry\TenancyDeclaration;
use Erpify\Shared\Tenancy\Infrastructure\Registry\TenancyRegistry;
use Erpify\Tests\Doctrine\TestDebugDataHolder;
use Erpify\Tests\Functional\Gate\TenantIsolation\CollectionProbe;
use Erpify\Tests\Functional\Gate\TenantIsolation\ForeignIdProbe;
use Erpify\Tests\Functional\Gate\TenantIsolation\HeldValueProbe;
use Erpify\Tests\Functional\Gate\TenantIsolation\OwnRowsProbe;
use Erpify\Tests\Functional\Gate\TenantIsolation\TenantExchange;
use Erpify\Tests\Support\TenantRouteProbe;
use Erpify\Tests\Support\TenantRouteRules;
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
 * A clause owed to a story (`until mt-<n>`) runs the same probe, which must still fail, and any other must pass. So
 * the day a clause is settled is the day its mark has to go, and no story can settle it by losing the probe.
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
        // It keeps every query with its trace, by static state that nothing in this lane empties.
        (new TestDebugDataHolder())->resetScenario();
        parent::tearDown();
    }

    #[DataProvider('provideEveryClauseIsSettledOrStillOwedCases')]
    #[Test]
    public function everyClauseIsSettledOrStillOwed(string $route): void
    {
        $complaints = [];
        $collection = new CollectionProbe($this->exchange);

        foreach ($this->probesOf($route) as $probe) {
            if (!$probe->continuesACollection()) {
                $this->exchange->seed();
            }

            $violations = \iterator_to_array($this->judge($probe, $collection)->violations($route, $probe), false);

            if (!$probe->isOwed()) {
                \array_push($complaints, ...$violations);
            } elseif ([] === $violations) {
                $complaints[] = \sprintf('`%s` passes, so nothing is owed: remove its `until`.', $probe);
            }
        }

        $this->assertSame([], $complaints, \sprintf("%s\n  %s", $route, \implode("\n  ", $complaints)));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideEveryClauseIsSettledOrStillOwedCases(): iterable
    {
        foreach (self::registry() as $route => $declaration) {
            if ([] !== TenantRouteRules::probes($declaration)) {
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

    private function judge(
        TenantRouteProbe $probe,
        CollectionProbe $collection,
    ): CollectionProbe|ForeignIdProbe|HeldValueProbe|OwnRowsProbe {
        return match ($probe->kind) {
            TenantRouteProbe::COLLECTION, TenantRouteProbe::COUNT, TenantRouteProbe::CURSOR => $collection,
            TenantRouteProbe::ACCEPTS => new HeldValueProbe($this->exchange),
            TenantRouteProbe::METHOD => new OwnRowsProbe($this->exchange),
            default => new ForeignIdProbe($this->exchange),
        };
    }
}
