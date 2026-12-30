<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Tests\Support\TenantBypassAllowlist;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * What no line of `api/.tenant-bypass-allowlist` may say, over lines that say it.
 *
 * @internal
 */
#[CoversNothing]
final class TenantBypassAllowlistGateTest extends TestCase
{
    #[DataProvider('provideALineThatIsNoReasonIsRefusedCases')]
    #[Test]
    public function aLineThatIsNoReasonIsRefused(string $line, string $complaint): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageIsOrContains($complaint);

        TenantBypassAllowlist::parse([$line]);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideALineThatIsNoReasonIsRefusedCases(): iterable
    {
        yield 'nothing' => ['A.php::find', 'states its reason'];
        yield 'an empty one' => ['A.php::find =>  ', 'states its reason'];
        yield 'a debt' => ['A.php::find => no predicate until mt-22', 'puts an isolation off'];
        yield 'a debt over a connection' => ['A.php::sweep connection => unscoped for now', 'puts an isolation off'];
    }

    #[Test]
    public function aReasonIsReadByWhatItExempts(): void
    {
        $this->assertSame(
            ['A.php::find' => 'it lists rows', 'A.php::sweep connection' => 'one queue'],
            TenantBypassAllowlist::parse(['A.php::find => it lists rows', 'A.php::sweep connection => one queue']),
        );
    }
}
