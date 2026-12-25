<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\I18n\Domain;

use Erpify\Shared\I18n\Domain\Locale;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(Locale::class)]
final class LocaleTest extends TestCase
{
    public function testTheWireValuesAreTheTokensTheClientResolvesItsPagesFrom(): void
    {
        $this->assertSame(['en', 'es'], Locale::values());
    }
}
