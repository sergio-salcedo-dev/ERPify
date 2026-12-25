<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\I18n\Infrastructure\Http;

use Erpify\Shared\I18n\Domain\Locale;
use Erpify\Shared\I18n\Infrastructure\Http\PreferredLocale;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[CoversClass(PreferredLocale::class)]
final class PreferredLocaleTest extends TestCase
{
    #[DataProvider('provideTheHeaderIsNegotiatedAgainstTheClosedSetCases')]
    public function testTheHeaderIsNegotiatedAgainstTheClosedSet(?string $header, Locale $expected): void
    {
        $request = Request::create('/api/v1/anything');
        $request->headers->remove('Accept-Language');

        if (null !== $header) {
            $request->headers->set('Accept-Language', $header);
        }

        $this->assertSame($expected, (new PreferredLocale())->of($request));
    }

    /**
     * @return iterable<string, array{string|null, Locale}>
     */
    public static function provideTheHeaderIsNegotiatedAgainstTheClosedSetCases(): iterable
    {
        yield 'no header' => [null, Locale::EN];
        yield 'an empty header' => ['', Locale::EN];
        yield 'Spanish' => ['es', Locale::ES];
        yield 'English' => ['en', Locale::EN];
        yield 'a regional tag' => ['es-ES', Locale::ES];
        yield 'a region this application has no variant for' => ['es-419', Locale::ES];
        yield 'an upper-case tag' => ['ES', Locale::ES];
        yield 'a browser list, preferred first' => ['es-ES,es;q=0.9,en;q=0.8', Locale::ES];
        yield 'weights outrank position' => ['en;q=0.5, es;q=0.9', Locale::ES];
        yield 'an unsupported language before a supported one' => ['de, fr;q=0.9, es;q=0.1', Locale::ES];
        yield 'only unsupported languages' => ['de, fr;q=0.9', Locale::EN];
        yield 'a wildcard names no language' => ['*', Locale::EN];
        yield 'a refused language is not chosen' => ['es;q=0', Locale::EN];
        yield 'a refused language is not chosen, spelled in upper case' => ['es;Q=0', Locale::EN];
        yield 'a tag that only starts like a supported one' => ['esx', Locale::EN];
        yield 'a path' => ['../es', Locale::EN];
        yield 'markup' => ['<script>es</script>', Locale::EN];
        yield 'a malformed weight' => ['es;q=abc', Locale::EN];
        yield 'bytes that are not text' => ["\xff\xfe\x00", Locale::EN];
        yield 'a header longer than any browser sends' => [\str_repeat('de;q=0.1,', 200) . 'es', Locale::EN];
    }
}
