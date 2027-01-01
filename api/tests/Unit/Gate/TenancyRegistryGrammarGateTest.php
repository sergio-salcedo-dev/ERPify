<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Shared\Tenancy\Infrastructure\Registry\TenancyRegistry;
use Erpify\Shared\Tenancy\Infrastructure\Registry\UnusableTenancyRegistry;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * What no line of a tenancy registry may say, whichever file it is in: they share one parser.
 *
 * @internal
 */
#[CoversNothing]
final class TenancyRegistryGrammarGateTest extends TestCase
{
    #[DataProvider('provideAMalformedLineIsRefusedCases')]
    #[Test]
    public function aMalformedLineIsRefused(string $line): void
    {
        $this->expectException(UnusableTenancyRegistry::class);

        TenancyRegistry::parse($line);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAMalformedLineIsRefusedCases(): iterable
    {
        yield 'no verdict' => ['bank'];
        yield 'an empty verdict' => ['bank => '];
        yield 'an empty clause' => ['bank => platform ::  :: x'];
    }

    #[DataProvider('provideALineThatLeavesSomethingToIsolateLaterIsRefusedCases')]
    #[Test]
    public function aLineThatLeavesSomethingToIsolateLaterIsRefused(string $line): void
    {
        $this->expectException(UnusableTenancyRegistry::class);
        $this->expectExceptionMessageIsOrContains('puts an isolation off');

        TenancyRegistry::parse($line);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideALineThatLeavesSomethingToIsolateLaterIsRefusedCases(): iterable
    {
        yield 'a table' => ['bank => tenant-owned :: unscoped until mt-3'];
        yield 'nothing but the debt' => ['bank => unscoped until mt-3'];
        yield 'a debt to nobody' => ['bank => tenant-owned :: unscoped until later'];
        yield 'a debt in the middle' => ['bank => tenant-owned :: unscoped until mt-3 :: note'];
        yield 'a table without its policy' => ['bank => tenant-owned :: no policy until mt-8: a reason'];
        yield 'the same, in other words' => ['bank => tenant-owned :: No policy yet'];
        yield 'a clause of a route' => ['bank_get => tenant-scoped :: path id=bank until mt-3'];
        yield 'a clause misspelt' => ['bank_get => tenant-scoped :: path id=bank untill mt-3'];
        yield 'a route' => ['bank_get => tenant-scoped :: path id=bank :: unscoped until mt-3'];
        yield 'a command' => ['bank:list => tenant-bound :: unscoped until mt-8'];
        yield 'a word that goes on' => ['bank => tenant-owned :: unscoped_yet'];
        yield 'joined by a dash' => ['bank => platform :: no-policy'];
        yield 'joined by a line below' => ['bank => platform :: no_policy'];
        yield 'with a word between' => ['bank => platform :: no RLS policy'];
        yield 'a story without its dash' => ['bank => platform :: see mt3'];
        yield 'an entry point with its reason' => ['bank:list => platform :: housekeeping :: unscoped until mt-8'];
    }
}
