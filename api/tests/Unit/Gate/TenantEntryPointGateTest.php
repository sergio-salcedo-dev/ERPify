<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Shared\Tenancy\Infrastructure\Registry\TenancyDeclaration;
use Erpify\Shared\Tenancy\Infrastructure\Registry\TenancyRegistry;
use Erpify\Tests\Support\TenancyRegistryRules;
use Erpify\Tests\Support\TenantEntryPoint;
use Erpify\Tests\Support\TenantEntryPointRules;
use Erpify\Tests\Support\TenantEntryPoints;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Every command, message handler and schedule message of the tree is classified in `api/.tenant-entry-points`,
 * and the classification agrees with what its code declares. What a green does not prove is listed there.
 *
 * @internal
 */
#[CoversNothing]
final class TenantEntryPointGateTest extends TestCase
{
    /**
     * Every other assertion is satisfied by an empty universe, so the sweep proves it reached one of each kind.
     */
    #[Test]
    public function theSweepReachesEveryKindOfEntryPoint(): void
    {
        $kinds = \array_count_values(\array_map(
            static fn (TenantEntryPoint $entryPoint): string => $entryPoint->kind,
            TenantEntryPoints::inSource(),
        ));

        $this->assertGreaterThanOrEqual(20, $kinds[TenantEntryPoint::COMMAND] ?? 0);
        $this->assertGreaterThanOrEqual(30, $kinds[TenantEntryPoint::HANDLER] ?? 0);
        $this->assertGreaterThanOrEqual(25, $kinds[TenantEntryPoint::SCHEDULED] ?? 0);
    }

    #[Test]
    public function everyEntryPointIsClassifiedAsItsCodeDeclares(): void
    {
        $violations = TenantEntryPointRules::violations($this->registry(), TenantEntryPoints::inSource());

        $this->assertSame([], $violations, \sprintf(
            "api/.tenant-entry-points and api/src disagree. The registry's header says how to decide:\n  %s",
            \implode("\n  ", $violations),
        ));
    }

    #[Test]
    public function everyOwedLineNamesAStory(): void
    {
        $this->assertSame([], TenancyRegistryRules::owedToNobody($this->registry(), TenancyRegistryRules::storyIds()));
    }

    /**
     * @return array<string, TenancyDeclaration>
     */
    private function registry(): array
    {
        return TenancyRegistry::read(\dirname(__DIR__, 3) . '/.tenant-entry-points');
    }
}
