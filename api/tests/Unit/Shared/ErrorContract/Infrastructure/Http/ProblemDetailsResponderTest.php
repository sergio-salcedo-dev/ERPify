<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\ErrorContract\Infrastructure\Http;

use Erpify\Shared\ErrorContract\Application\ProblemDetails;
use Erpify\Shared\ErrorContract\Application\ProblemLocaliser;
use Erpify\Shared\ErrorContract\Infrastructure\Http\ProblemDetailsResponder;
use Erpify\Shared\I18n\Infrastructure\Http\PreferredLocale;
use Erpify\Tests\Double\I18n\InMemoryMessageCatalogue;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;

/**
 * @internal
 */
#[CoversClass(ProblemDetailsResponder::class)]
final class ProblemDetailsResponderTest extends TestCase
{
    private const string INSTANCE = '0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1a2c';

    private const string CORRELATION_ID = '0190e9c2-7b5a-7d40-9c8f-2f9b5d3e1a2c';

    public function testStatusCodeMatchesProblemDetailsStatus(): void
    {
        $problemDetails = $this->makeProblemDetails(status: 404, type: 'not-found', title: 'Bank not found');

        $response = $this->responder()->respond($problemDetails, new Request());

        $this->assertSame(
            \Symfony\Component\HttpFoundation\Response::HTTP_NOT_FOUND,
            $response->getStatusCode(),
            (string) $response->getContent(),
        );
    }

    public function testContentTypeHeaderIsExactProblemJsonWithNoCharsetSuffix(): void
    {
        $problemDetails = $this->makeProblemDetails(status: 500);

        $response = $this->responder()->respond($problemDetails, new Request());

        $this->assertSame('application/problem+json', $response->headers->get('Content-Type'));
    }

    public function testCacheControlHeaderCarriesNoStoreDirective(): void
    {
        $problemDetails = $this->makeProblemDetails(status: 500);

        $response = $this->responder()->respond($problemDetails, new Request());

        // Symfony's ResponseHeaderBag::computeCacheControlValue() appends `, private` when neither
        // `public` nor `s-maxage` is explicitly set. The response must carry `no-store`;
        // RFC 7234 § 5.2.2.5 makes `no-store` strictly subsume `private`, so the extra directive is
        // semantically redundant. Assert containment of the load-bearing directive.
        $cacheControl = $response->headers->get('Cache-Control');
        $this->assertNotNull($cacheControl);
        $this->assertStringContainsString('no-store', $cacheControl);
    }

    public function testBodyIsJsonEncodedToArrayOutput(): void
    {
        $problemDetails = $this->makeProblemDetails(status: 422, type: 'validation-failed', title: 'Validation failed');

        $response = $this->responder()->respond($problemDetails, new Request());

        $decoded = \json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame($problemDetails->toArray(), $decoded);
    }

    public function testBodyEncodesUtf8LiterallyWithJsonUnescapedUnicode(): void
    {
        $problemDetails = new ProblemDetails(
            type: 'not-found',
            title: 'Não encontrado — 資源未找到',
            status: 404,
            detail: null,
            instance: self::INSTANCE,
            correlationId: self::CORRELATION_ID,
        );

        $response = $this->responder()->respond($problemDetails, new Request());

        $body = (string) $response->getContent();

        $this->assertStringContainsString('Não encontrado — 資源未找到', $body);
        $this->assertStringNotContainsString(
            '\u',
            $body,
            'JSON_UNESCAPED_UNICODE must emit literal UTF-8 (no \uXXXX escapes).',
        );
    }

    public function testBodyIsByteForByteStableAcrossRepeatedCalls(): void
    {
        $problemDetails = $this->makeProblemDetails(status: 409, type: 'conflict', title: 'Already exists');

        $problemDetailsResponder = $this->responder();
        $first = (string) $problemDetailsResponder->respond($problemDetails, new Request())->getContent();
        $second = (string) $problemDetailsResponder->respond($problemDetails, new Request())->getContent();

        $this->assertSame($first, $second);
    }

    public function testReturnsIndependentResponseInstances(): void
    {
        $problemDetails = $this->makeProblemDetails(status: 404, type: 'not-found', title: 'a');
        $second = $this->makeProblemDetails(status: 409, type: 'conflict', title: 'b');

        $problemDetailsResponder = $this->responder();

        $firstResponse = $problemDetailsResponder->respond($problemDetails, new Request());
        $secondResponse = $problemDetailsResponder->respond($second, new Request());

        $this->assertNotSame($firstResponse, $secondResponse, 'The responder must build a fresh Response per call.');
        $this->assertSame(
            \Symfony\Component\HttpFoundation\Response::HTTP_NOT_FOUND,
            $firstResponse->getStatusCode(),
            (string) $firstResponse->getContent(),
        );
        $this->assertSame(
            \Symfony\Component\HttpFoundation\Response::HTTP_CONFLICT,
            $secondResponse->getStatusCode(),
            (string) $secondResponse->getContent(),
        );
    }

    public function testExtensionsFlowThroughInDeterministicOrder(): void
    {
        $problemDetails = new ProblemDetails(
            type: 'validation-failed',
            title: 'Validation failed',
            status: 422,
            detail: null,
            instance: self::INSTANCE,
            correlationId: self::CORRELATION_ID,
            extensions: [
                'violations' => [
                    ['field' => 'name', 'message' => 'NotBlank', 'code' => 'IS_BLANK'],
                ],
                'truncated' => false,
            ],
        );

        $response = $this->responder()->respond($problemDetails, new Request());

        $decoded = \json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);

        $this->assertSame(
            ['type', 'title', 'status', 'instance', 'correlation-id', 'violations', 'truncated'],
            \array_keys($decoded),
        );
    }

    /**
     * The varying header belongs to the English answer too: a store that saw only that one would otherwise hand it
     * to a reader who asks for Spanish.
     */
    public function testTheTitleIsWordedInTheLanguageTheRequestAsksForAndEnglishWhenItAsksForNone(): void
    {
        $problem = $this->makeProblemDetails(status: 409, type: 'conflict');
        $asking = new Request();
        $asking->headers->set('Accept-Language', 'es-ES,es;q=0.9,en;q=0.8');

        $spanish = $this->responder()->respond($problem, $asking);
        $english = $this->responder()->respond($problem, new Request());

        $this->assertStringContainsString('"title":"Entra en conflicto."', (string) $spanish->getContent());
        $this->assertSame('es', $spanish->headers->get('Content-Language'));
        $this->assertSame('Accept-Language', $spanish->headers->get('Vary'));
        $this->assertStringContainsString('"title":"Generic title"', (string) $english->getContent());
        $this->assertSame('en', $english->headers->get('Content-Language'));
        $this->assertSame('Accept-Language', $english->headers->get('Vary'));
    }

    public function testSourceFileContainsNoBannedImports(): void
    {
        $sourcePath = \dirname(__DIR__, 6)
            . '/src/Shared/ErrorContract/Infrastructure/Http/ProblemDetailsResponder.php';
        $this->assertFileExists($sourcePath);

        $contents = \file_get_contents($sourcePath);
        $this->assertNotFalse($contents);

        $banned = [
            'use Erpify\Shared\Kernel\Application\\',
            'use Erpify\Shared\Http\Infrastructure\Responder\ResponderInterface',
            'use Symfony\Component\HttpFoundation\JsonResponse',
            'use Doctrine\\',
            'use Symfony\Component\Messenger\\',
        ];

        foreach ($banned as $needle) {
            $this->assertStringNotContainsString(
                $needle,
                $contents,
                \sprintf('ProblemDetailsResponder.php must not contain "%s".', $needle),
            );
        }
    }

    private function responder(): ProblemDetailsResponder
    {
        return new ProblemDetailsResponder(
            new ProblemLocaliser(new InMemoryMessageCatalogue(['conflict' => 'Entra en conflicto.']), new NullLogger()),
            new PreferredLocale(),
        );
    }

    private function makeProblemDetails(
        int $status,
        string $type = 'about:blank',
        string $title = 'Generic title',
    ): ProblemDetails {
        return new ProblemDetails(
            type: $type,
            title: $title,
            status: $status,
            detail: null,
            instance: self::INSTANCE,
            correlationId: self::CORRELATION_ID,
        );
    }
}
