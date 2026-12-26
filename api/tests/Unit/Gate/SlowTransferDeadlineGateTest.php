<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Gate;

use Erpify\Backoffice\Audit\Application\Export\ExportAuditTimeline;
use Erpify\Backoffice\Audit\Infrastructure\Persistence\Dbal\DbalAuditTimelineSnapshot;
use Erpify\Backoffice\Audit\Infrastructure\Persistence\Dbal\DbalAuditTimelineSnapshots;
use Erpify\Documents\Document\Domain\UploadLimits;
use Erpify\Documents\Document\Infrastructure\Controller\ReadDocumentController;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Every route that sends a file at the client's pace is held to a minimum one at the edge, and nothing else is.
 * The routes are found by what they return (`StreamedResponse`, in the source of every controller), their paths by the
 * router's own inventory (`api/.route-manifest.json`), and the limits are read from the Caddyfile.
 *
 * What a green does not prove: that the running Caddy enforces it (measured by hand with a client that reads a few
 * bytes a second, because waiting for it takes minutes), that a route answering a large body in one `Response` needs
 * none, or that a controller streaming through a class of its own is seen.
 *
 * @internal
 */
#[CoversNothing]
final class SlowTransferDeadlineGateTest extends TestCase
{
    private const array MATCHERS = [
        'backoffice_audit_timeline_export' => 'auditExport',
        'documents_read' => 'documentRead',
    ];

    private const string ID = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b';

    #[Test]
    public function everyControllerThatStreamsIsNamedHere(): void
    {
        $streaming = [];
        $controllers = \glob(\dirname(__DIR__, 3) . '/src/*/*/Infrastructure/{Controller,Http}/*.php', GLOB_BRACE);
        $this->assertGreaterThan(40, \count((array) $controllers), 'the sweep reached the controllers');

        foreach ((array) $controllers as $controller) {
            if (\str_contains((string) \file_get_contents((string) $controller), 'new StreamedResponse(')) {
                $streaming[] = \basename((string) $controller, '.php');
            }
        }

        $this->assertSame(['AuditTimelineExportController', 'ReadDocumentController'], $streaming);
    }

    #[Test]
    #[DataProvider('provideTheMatcherAdmitsItsRouteHoweverItIsSpelledAndNoOtherCases')]
    public function theMatcherAdmitsItsRouteHoweverItIsSpelledAndNoOther(string $route, string $matcher): void
    {
        $paths = $this->paths();
        $pattern = '~' . $this->pattern($matcher) . '~';
        $path = $paths[$route] ?? $this->fail(\sprintf('The router no longer declares %s.', $route));

        $this->assertMatchesRegularExpression($pattern, $path);
        $this->assertMatchesRegularExpression($pattern, '/index.php' . $path);
        $this->assertDoesNotMatchRegularExpression($pattern, '/.well-known/mercure');

        $admitted = \array_filter($paths, static fn (string $path): bool => 1 === \preg_match($pattern, $path));
        $this->assertSame([$route], \array_keys($admitted));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideTheMatcherAdmitsItsRouteHoweverItIsSpelledAndNoOtherCases(): iterable
    {
        foreach (self::MATCHERS as $route => $matcher) {
            yield $route => [$route, $matcher];
        }
    }

    /**
     * A refusal has to be able to leave after the longest preparation; past that the client must keep a pace, and PHP,
     * whose limit is a fatal error, has to be the last to act.
     */
    #[Test]
    public function theLimitsAreInOrder(): void
    {
        [$grace, $rate] = $this->limits('auditExport');
        $preparation = ExportAuditTimeline::MAX_MEASURING_SECONDS + DbalAuditTimelineSnapshots::STATEMENT_SECONDS;
        $this->assertGreaterThan($preparation, $grace);
        $this->assertGreaterThan(0, $rate, 'without a rate, the limit starts again at every write');
        $this->assertGreaterThan(
            \max($grace, DbalAuditTimelineSnapshots::MAX_SECONDS),
            DbalAuditTimelineSnapshot::PAGE_BUDGET_SECONDS,
        );

        [$grace, $rate] = $this->limits('documentRead');
        $this->assertSame(UploadLimits::DEADLINE_MARGIN_SECONDS, $grace);
        $this->assertSame(UploadLimits::MIN_THROUGHPUT_BYTES_PER_SECOND, $rate);
        $this->assertGreaterThan(
            UploadLimits::deadlineSecondsFor(UploadLimits::MAX_ORIGINAL_BYTES),
            ReadDocumentController::CHUNK_BUDGET_SECONDS,
        );
    }

    /**
     * @return array{int, int} the seconds before the pace counts, and the bytes per second it asks for
     */
    private function limits(string $matcher): array
    {
        $this->assertSame(1, \preg_match(
            '~^\t\ttimeouts @' . $matcher . ' \{\n\t{3}write_timeout (\d+)s (\d+)\n\t\t\}$~m',
            $this->caddyfile(),
            $limits,
        ), \sprintf('The Caddyfile gives @%s no write_timeout with a minimum rate.', $matcher));

        return [(int) ($limits[1] ?? 0), (int) ($limits[2] ?? 0)];
    }

    private function pattern(string $matcher): string
    {
        $this->assertSame(1, \preg_match(
            '~^\t\t@' . $matcher . ' \{\n\t{3}path index\.php\n'
            . '\t{3}vars_regexp \{http\.request\.orig_uri\.path\} (\S+)\n\t\t\}$~m',
            $this->caddyfile(),
            $pattern,
        ), \sprintf('The Caddyfile no longer declares @%s by its original path alone.', $matcher));

        return $pattern[1] ?? '';
    }

    /**
     * @return array<string, string> route name → a path the router answers under it
     */
    private function paths(): array
    {
        $manifest = \json_decode((string) \file_get_contents(\dirname(__DIR__, 3) . '/.route-manifest.json'), true);
        $this->assertIsArray($manifest);
        $paths = [];

        foreach ($manifest as $name => $route) {
            $path = \is_array($route) ? $route['path'] ?? null : null;
            $this->assertIsString($path);
            $paths[(string) $name] = \str_replace('{id}', self::ID, $path);
        }

        return $paths;
    }

    private function caddyfile(): string
    {
        return (string) \file_get_contents(\dirname(__DIR__, 3) . '/frankenphp/Caddyfile');
    }
}
