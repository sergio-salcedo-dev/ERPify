<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Preferences\Domain;

use Erpify\Iam\Preferences\Domain\Enum\Language;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(Language::class)]
final class LanguageTest extends TestCase
{
    public function testTheWireValuesAreTheTokensTheClientResolvesItsPagesFrom(): void
    {
        $this->assertSame(['en', 'es'], Language::values());
    }
}
