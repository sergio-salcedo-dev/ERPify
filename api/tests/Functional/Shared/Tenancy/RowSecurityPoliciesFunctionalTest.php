<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Tenancy;

use Doctrine\DBAL\Connection;
use Erpify\Shared\Tenancy\Infrastructure\RowSecurity\RowSecurityPolicies;
use Erpify\Shared\Tenancy\Infrastructure\RowSecurity\TablePolicies;
use Erpify\Tests\Functional\ResolvesContainerServices;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Each verdict over the policies the migrations wrote, read off the catalogue, and then over the same ones with a
 * single thing changed.
 *
 * @phpstan-type Policy array{permissive: bool, command: string, roles: string, using: ?string, check: ?string}
 *
 * @internal
 */
#[CoversClass(RowSecurityPolicies::class)]
#[CoversClass(TablePolicies::class)]
final class RowSecurityPoliciesFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;

    #[Test]
    public function theTablesOfAnOrganizationAreHeldToIt(): void
    {
        foreach (['bank' => [], 'membership' => ['user_id'], 'document' => []] as $table => $columns) {
            $policies = $this->policiesOf($table);

            $this->assertTrue($policies->holdRowsToOrganization(), $table);
            $this->assertSame($columns, $policies->provenKeyColumns(), $table);
            $this->assertNull($policies->nobodysKeyColumn(), $table);
            $this->assertFalse($policies->holdRowsOfALog(), $table);
        }
    }

    #[Test]
    public function aTableWithRowsOfNobodyNamesTheKeyThatShowsOne(): void
    {
        $image = $this->policiesOf('image');

        $this->assertSame('id', $image->nobodysKeyColumn());
        $this->assertFalse($image->holdRowsToOrganization());

        $reversed = new RowSecurityPolicies(true, \array_reverse($this->rowsOf('image')));
        $this->assertSame('id', $reversed->nobodysKeyColumn());
    }

    #[Test]
    public function theLogsAreHeldAsLogs(): void
    {
        foreach (['audit_log', 'event_store'] as $table) {
            $policies = $this->policiesOf($table);

            $this->assertTrue($policies->holdRowsOfALog(), $table);
            $this->assertFalse($policies->holdRowsToOrganization(), $table);
            $this->assertNull($policies->nobodysKeyColumn(), $table);
            $this->assertSame([], $policies->provenKeyColumns(), $table);
        }
    }

    #[Test]
    public function withNoPolicyNothingIsHeld(): void
    {
        $this->assertArrayNotHasKey('identity_user', $this->tables());
        $this->assertNothingIsHeld(new RowSecurityPolicies(true, []));
    }

    #[DataProvider('provideATableHeldCases')]
    #[Test]
    public function policiesThatAreNotForcedHoldNothing(string $table): void
    {
        $this->assertNothingIsHeld(new RowSecurityPolicies(false, $this->rowsOf($table)));
    }

    /**
     * @param 'check'|'command'|'permissive'|'roles'|'using' $part
     */
    #[DataProvider('provideAPolicyChangedInOneThingHoldsNothingCases')]
    #[Test]
    public function aPolicyChangedInOneThingHoldsNothing(string $table, string $part, bool|string $value): void
    {
        $rows = $this->rowsOf($table);

        foreach (\array_keys($rows) as $position) {
            $changed = $rows;
            /** @var Policy $policy */
            $policy = [...$rows[$position], $part => $value];
            $changed[$position] = $policy;

            $this->assertNothingIsHeld(new RowSecurityPolicies(true, $changed), (string) $position);
        }
    }

    /**
     * @return iterable<string, array{string, string, bool|string}>
     */
    public static function provideAPolicyChangedInOneThingHoldsNothingCases(): iterable
    {
        foreach (self::provideATableHeldCases() as [$table]) {
            yield $table . ', restrictive' => [$table, 'permissive', false];
            yield $table . ', for one role' => [$table, 'roles', '{10}'];
            yield $table . ', for deletions alone' => [$table, 'command', 'd'];
            yield $table . ', reading everything' => [$table, 'using', 'true'];
            yield $table . ', writing anything' => [$table, 'check', 'true'];
        }
    }

    #[DataProvider('provideATableHeldCases')]
    #[Test]
    public function onePolicyMoreHoldsNothing(string $table): void
    {
        $rows = $this->rowsOf($table);
        $first = $rows[0] ?? null;
        $this->assertNotNull($first);

        $this->assertNothingIsHeld(new RowSecurityPolicies(true, [...$rows, [...$first, 'command' => 'd']]));
        $this->assertNothingIsHeld(new RowSecurityPolicies(true, [...$rows, $first]), 'the same one twice');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideATableHeldCases(): iterable
    {
        yield 'of an organization' => ['bank'];
        yield 'with a proven key' => ['membership'];
        yield 'that refuses nobody' => ['document'];
        yield 'with rows of nobody' => ['image'];
        yield 'the trail' => ['audit_log'];
        yield 'the event log' => ['event_store'];
    }

    /** A key is proven with nobody in context, whom this policy answers with an error. */
    #[Test]
    public function aTableThatRefusesNobodyHasNoArmForAProvenKey(): void
    {
        $arms = \array_filter(
            $this->rowsOf('membership'),
            static fn (array $policy): bool => 'r' === $policy['command'],
        );

        $this->assertCount(1, $arms);
        $this->assertNothingIsHeld(
            new RowSecurityPolicies(true, [...$this->rowsOf('document'), ...\array_values($arms)]),
        );
    }

    /** The log is three policies, and each of them is missed. */
    #[Test]
    public function theEventLogWithOnePolicyLessIsNotHeld(): void
    {
        $rows = $this->rowsOf('event_store');
        $this->assertCount(3, $rows);

        foreach (\array_keys($rows) as $position) {
            $fewer = $rows;
            unset($fewer[$position]);

            $this->assertNothingIsHeld(new RowSecurityPolicies(true, \array_values($fewer)));
        }
    }

    private function assertNothingIsHeld(RowSecurityPolicies $policies, string $which = ''): void
    {
        $this->assertFalse($policies->holdRowsToOrganization(), $which);
        $this->assertFalse($policies->holdRowsOfALog(), $which);
        $this->assertNull($policies->nobodysKeyColumn(), $which);
    }

    /**
     * @return list<Policy>
     */
    private function rowsOf(string $table): array
    {
        /** @var list<Policy> $rows */
        $rows = (new ReflectionProperty(RowSecurityPolicies::class, 'policies'))->getValue($this->policiesOf($table));

        return $rows;
    }

    private function policiesOf(string $table): RowSecurityPolicies
    {
        $tables = $this->tables();
        $this->assertArrayHasKey($table, $tables);

        return $tables[$table];
    }

    /**
     * @return array<string, RowSecurityPolicies>
     */
    private function tables(): array
    {
        return TablePolicies::of($this->service(Connection::class));
    }
}
