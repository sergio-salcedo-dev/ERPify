<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Shared\Tenancy\Infrastructure\Registry\TenancyDeclaration;
use Erpify\Shared\Tenancy\Infrastructure\Registry\TenancyRegistry;
use Erpify\Tests\Support\ApiSourceFiles;
use Erpify\Tests\Support\TenancyRegistryRules;
use Erpify\Tests\Support\TenantRoute;
use Erpify\Tests\Support\TenantRouteRules;
use Erpify\Tests\Support\TenantRoutes;
use Erpify\Tests\Support\TenantRouteSourceMaps;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Every route of the manifest is classified in `api/.tenant-isolation-policy`, and each line names every probe its
 * route owes. What a green does not prove is listed there.
 *
 * @internal
 */
#[CoversNothing]
final class TenantIsolationPolicyGateTest extends TestCase
{
    /**
     * The other assertions compare the registry with what is read off the manifest and the OpenAPI document, so a
     * reader that found no parameter, no id and no page would agree with a registry that names none.
     */
    #[Test]
    public function theUniverseIsReadWithItsIdsAndItsPages(): void
    {
        $routes = TenantRoutes::inManifest($this->apiRoot());

        $this->assertGreaterThan(60, \count($routes));
        $this->assertSame(['bankId'], $this->route($routes, 'backoffice_bank_account_create')->uuidBodyProperties);
        $this->assertSame(['id', 'page'], $this->route($routes, 'documents_preview')->pathParameters);
        $this->assertTrue($this->route($routes, 'backoffice_bank_search')->isPaginated);
        $this->assertTrue($this->route($routes, 'identity_login')->isPublic);
        $this->assertTrue($this->route($routes, 'backoffice_bank_logo_set')->hasUndocumentedBody);
    }

    #[Test]
    public function everyRouteIsClassifiedWithTheProbesItOwes(): void
    {
        $violations = TenantRouteRules::violations(
            $this->registry(),
            TenantRoutes::inManifest($this->apiRoot()),
        );

        $this->assertSame([], $violations, \sprintf(
            "api/.tenant-isolation-policy and the application's routes disagree. The registry's header says how to "
            . "decide:\n  %s",
            \implode("\n  ", $violations),
        ));
    }

    #[Test]
    public function everySortAndIdFilterARepositoryDeclaresIsProbed(): void
    {
        $sources = [];

        foreach (ApiSourceFiles::phpFiles() as $file) {
            $sources[] = (string) \file_get_contents($file->getPathname());
        }

        $sortMaps = TenantRouteSourceMaps::sortMapsIn($sources);
        $idFilters = TenantRouteSourceMaps::idFiltersIn($sources);

        $this->assertNotSame([], $sortMaps);
        $this->assertNotSame([], \array_filter($idFilters));
        $this->assertSame([], TenantRouteSourceMaps::sortViolations($this->registry(), $sortMaps));
        $this->assertSame([], TenantRouteSourceMaps::filterViolations($this->registry(), $idFilters));
    }

    #[Test]
    public function everyOwedClauseNamesAStory(): void
    {
        $this->assertSame([], TenantRouteRules::owedToNobody($this->registry(), TenancyRegistryRules::storyIds()));
    }

    /**
     * @return array<string, TenancyDeclaration>
     */
    private function registry(): array
    {
        return TenancyRegistry::read($this->apiRoot() . '/.tenant-isolation-policy');
    }

    /**
     * @param array<string, TenantRoute> $routes
     */
    private function route(array $routes, string $name): TenantRoute
    {
        $this->assertArrayHasKey($name, $routes);

        return $routes[$name];
    }

    private function apiRoot(): string
    {
        return \dirname(__DIR__, 3);
    }
}
