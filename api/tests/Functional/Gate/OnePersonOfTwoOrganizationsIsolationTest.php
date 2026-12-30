<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Gate;

use Erpify\Shared\Tenancy\Infrastructure\Registry\TenancyDeclaration;
use Erpify\Shared\Tenancy\Infrastructure\Registry\TenancyRegistry;
use Erpify\Tests\Doctrine\TestDebugDataHolder;
use Erpify\Tests\Functional\Gate\TenantIsolation\TenantExchange;
use Erpify\Tests\Functional\Gate\TenantIsolation\TenantRouteJudges;
use Erpify\Tests\Support\TenantRouteProbe;
use Erpify\Tests\Support\TenantRouteRules;
use LogicException;
use Override;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * One person of both organizations, who may do everything in the first and only read in the second, over every
 * tenant-scoped route of `api/.tenant-isolation-policy`: signed in to either, they meet nothing of the other, and
 * nothing of what they may do there.
 *
 * {@see TenantIsolationHarnessTest} asks as somebody of one of the two, whose membership alone would keep the other's
 * rows away. Here the membership is there, and only the organization of the session does.
 *
 * @internal
 */
#[CoversNothing]
final class OnePersonOfTwoOrganizationsIsolationTest extends WebTestCase
{
    /** What reading lets somebody ask. Everything else answers 403, whatever they are in their other organization. */
    private const array ASKED_BY_WHO_READS = [
        'backoffice_bank_account_collection_search',
        'backoffice_bank_account_get',
        'backoffice_bank_account_iban_lookup',
        'backoffice_bank_account_realtime_authorize',
        'backoffice_bank_account_search',
        'backoffice_bank_count',
        'backoffice_bank_get',
        'backoffice_bank_realtime_authorize',
        'backoffice_bank_search',
        'organization_get',
        'shared_image_get',
    ];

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
        (new TestDebugDataHolder())->resetScenario();
        parent::tearDown();
    }

    #[DataProvider('provideTenantScopedRoutesCases')]
    #[Test]
    public function signedInToTheFirstNothingOfTheSecondIsGivenAway(string $route): void
    {
        $this->exchange->asOnePersonInTheirFirst();
        $this->assertGivesNothingAway($route);
    }

    #[DataProvider('provideTenantScopedRoutesCases')]
    #[Test]
    public function signedInToTheSecondNeitherTheRowsNorTheRolesOfTheFirstCount(string $route): void
    {
        $this->exchange->asOnePersonInTheirSecond();
        $this->exchange->seed();
        $refused = Response::HTTP_FORBIDDEN
            === $this->exchange->ask($route, $this->exchange->ours())->answer->status;

        $this->assertSame(\in_array($route, self::ASKED_BY_WHO_READS, true), !$refused, $route);

        if (!$refused) {
            $this->assertGivesNothingAway($route);

            return;
        }

        foreach ($this->probesOf($route) as $probe) {
            $this->assertRefusedForTheRowsOfTheFirst($route, $probe);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideTenantScopedRoutesCases(): iterable
    {
        foreach (self::registry() as $route => $declaration) {
            if ('tenant-scoped' === $declaration->verdict) {
                yield $route => [$route];
            }
        }
    }

    /**
     * Every clause that holds for somebody of one organization, held to somebody of both.
     */
    private function assertGivesNothingAway(string $route): void
    {
        $judges = new TenantRouteJudges($this->exchange);
        $complaints = [];

        foreach ($this->probesOf($route) as $probe) {
            if (!$probe->continuesACollection()) {
                $this->exchange->seed();
            }

            $violations = $judges->violations($route, $probe);

            if (!$probe->isOwed()) {
                \array_push($complaints, ...$violations);
            }
        }

        $this->assertSame([], $complaints, \sprintf("%s\n  %s", $route, \implode("\n  ", $complaints)));
    }

    private function assertRefusedForTheRowsOfTheFirst(string $route, TenantRouteProbe $probe): void
    {
        $first = $this->exchange->theirs();

        // A list or a method names no row, and what it answered its caller above is all it answers.
        foreach ($probe->resources as $resource) {
            $named = $first->value($resource);
            $sent = $this->exchange->ask($route, $this->exchange->ours(), $probe, $named);

            $this->assertSame(Response::HTTP_FORBIDDEN, $sent->answer->status, \sprintf('%s %s', $route, $resource));
            $this->assertSame([], $sent->answer->carries($first->hiddenFromOthers(), $named));
            $this->assertSame([], \iterator_to_array($sent->rows->to($first, $this->exchange->ours(), $named), false));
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
}
