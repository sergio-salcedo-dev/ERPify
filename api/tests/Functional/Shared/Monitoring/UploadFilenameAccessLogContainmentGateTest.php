<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Shared\Monitoring;

use CurlHandle;
use Erpify\Documents\Document\Domain\UploadLimits;
use Erpify\Tests\Support\Dig;
use Override;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The evidence PUT carries the caller's original filename, percent-encoded, in its query — so the access log
 * and the container log are the first sinks it reaches, before the application has validated anything. This
 * sends REAL, AUTHENTICATED PUTs through the running Caddy (the sibling `AccessLogQueryContainmentGateTest` is
 * GET-only) in the three shapes a body can end, each against an upload it declared first:
 *  - completed: a body just over 1 MB on the canonical path, which must be filed (201) — so the 1MB bound of
 *    every other route does not apply here;
 *  - aborted mid-body: the client stops sending, the read throws, and the application expires the upload's intent;
 *  - refused and aborted mid-body: the same cut, met by the drain of an upload already refused;
 *  - past the bound: one byte more than the route's cap, which the server refuses without running the application.
 * Each carries a distinctive name, and both sinks are searched for it, encoded and decoded; and once the request
 * has ended, no spool of its body remains in `upload_tmp_dir`.
 *
 * The session is the e2e administrator's, seeded into the dev stack the way `make pwa.test.e2e` seeds it
 * (idempotently, through the console) and signed in through Caddy. Every row a probe creates in the dev database
 * is removed after it, and the completed probe's sealed object with them ({@see DevStackUploadRows}).
 *
 * Two sinks are read: Caddy's access log, and the container's own log. The latter lives on the host (Docker's
 * json-file driver), so the dev entrypoint tees everything PID 1 writes into `CONTAINER_LOG_MIRROR`
 * (compose.dev.yaml) and this reads that copy; it must show the upload route being matched (the router records it on
 * stderr in dev), by the probe or by a second PUT where the probe never reaches PHP, before its silence about the
 * name means anything.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 * @SuppressWarnings("PHPMD.TooManyMethods") the probes, their two sinks and the cleanup of the dev rows
 */
#[CoversNothing]
final class UploadFilenameAccessLogContainmentGateTest extends TestCase
{
    private const string ORIGIN = 'https://localhost';

    /** Over Caddy's `1MB` (10^6) and over a mebibyte, so neither reading of the generic bound could admit it. */
    private const int OVER_ONE_MEGABYTE = 1_100_000;

    private const int ABORTED_SIZE = 1_000_000;

    private const int ABORT_AFTER_BYTES = 65_536;

    /** How long PHP may take to end an upload whose client is gone. */
    private const int ENDING_TIMEOUT_MICROSECONDS = 5_000_000;

    private const int ENDING_POLL_MICROSECONDS = 100_000;

    /** A body refused only after it arrived, sent slower than PHP's default 30 s limit would allow a drain. */
    private const int SLOW_REFUSED_SIZE = 1_300_000;

    private const int SLOW_BYTES_PER_SECOND = 35_000;

    /** The endings whose client is gone before any answer. */
    private const array CUT_BY_THE_CLIENT = ['aborted', 'refused and aborted'];

    /** The answer each other ending must get. */
    private const array EXPECTED_STATUS = [
        'completed' => 201,
        'gone' => 410,
        'refused slowly' => 410,
        'oversized' => 413,
    ];

    /** @var non-empty-string|null */
    private static ?string $cookieJar = null;

    private static ?string $session = null;

    private DevStackUploadRows $rows;

    /** @var list<string> */
    private array $intents = [];

    /** @var list<string> */
    private array $documents = [];

    public static function setUpBeforeClass(): void
    {
        DevStackUploadRows::prepare();

        $jar = \tempnam(\sys_get_temp_dir(), 'access-log-probe');
        self::$cookieJar = \is_string($jar) ? $jar : null;
        self::$session = DevStackUploadRows::signIn((string) self::$cookieJar);
    }

    public static function tearDownAfterClass(): void
    {
        if (null !== self::$session) {
            DevStackUploadRows::forgetSession(self::$session);
        }

        if (null !== self::$cookieJar && \is_file(self::$cookieJar)) {
            \unlink(self::$cookieJar);
        }
    }

    #[Override]
    protected function setUp(): void
    {
        $this->rows = new DevStackUploadRows();
    }

    protected function tearDown(): void
    {
        $this->rows->remove($this->intents, $this->documents);
        parent::tearDown();
    }

    #[Test]
    #[DataProvider('provideTheNameNeverReachesEitherSinkCases')]
    public function theNameNeverReachesEitherSink(string $ending): void
    {
        $name = 'sentinel-' . \bin2hex(\random_bytes(8)) . ' Acta é.pdf';
        $anchor = 'anchor' . \bin2hex(\random_bytes(10));
        $upload = $this->uploadFor($ending);
        $position = DevStackLogs::accessLogPosition();
        $mirrorOffset = DevStackLogs::mirrorSize();

        $token = \random_bytes(16);
        $status = $this->put($upload, $name, $anchor, $ending, $token);

        if ('oversized' === $ending) {
            $this->markTheContainerLog();
        }

        $written = DevStackLogs::accessLogWrittenSince($position, $anchor);
        $mirrored = DevStackLogs::mirrorWrittenSince($mirrorOffset);
        $this->assertNoSpoolHolds($token);

        $this->assertEnding($ending, $status, $written, $anchor, $upload);

        $this->assertStringContainsString('documents_upload_content', $mirrored, 'the route reached the container log');
        $this->assertStringNotContainsString('unhandled-exception', $mirrored, 'logged as a server fault');
        $this->assertStringContainsString('/api/v1/documents/uploads/', $written, 'the probe line arrived');

        foreach (
            [
                'the access log' => $written,
                'the container log' => $mirrored,
            ] as $sink => $contents
        ) {
            $this->assertStringNotContainsString(\rawurlencode($name), $contents, $sink . ' holds the encoded name');
            $this->assertStringNotContainsString(\urlencode($name), $contents, $sink . ' holds the form-encoded name');
            $this->assertStringNotContainsString(\explode(' ', $name)[0], $contents, $sink . ' holds the name');
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideTheNameNeverReachesEitherSinkCases(): iterable
    {
        yield 'completed' => ['completed'];
        yield 'aborted mid-body' => ['aborted'];
        yield 'refused, then aborted mid-body' => ['refused and aborted'];
        yield 'past the bound' => ['oversized'];
        yield 'refused, on a real session' => ['gone'];
        yield "refused, sent slower than PHP's default limit" => ['refused slowly'];
    }

    /**
     * A refused PUT targets an upload that was never declared, so the session is real and the answer is 410.
     */
    private function uploadFor(string $ending): string
    {
        return match ($ending) {
            'gone', 'refused slowly', 'refused and aborted' => '0190e9c2-7b5a-7d40-9c8f-' . \bin2hex(\random_bytes(6)),
            'completed' => $this->declare(self::OVER_ONE_MEGABYTE),
            'aborted' => $this->declare(self::ABORTED_SIZE),
            default => $this->declare(UploadLimits::MAX_ORIGINAL_BYTES),
        };
    }

    /**
     * A body refused by its declared length never reaches PHP, so it leaves no line in the container log. A second,
     * unrelated PUT does, which shows the log is being read before its silence about the name means anything.
     */
    private function markTheContainerLog(): void
    {
        $this->put($this->uploadFor('gone'), 'witness.pdf', 'witness', 'gone', \random_bytes(16));
    }

    private function assertEnding(string $ending, int $status, string $written, string $anchor, string $upload): void
    {
        if (isset(self::EXPECTED_STATUS[$ending])) {
            $this->assertSame(self::EXPECTED_STATUS[$ending], $status, 'the answer owed to ' . $ending);
        }

        if ('oversized' === $ending) {
            $this->assertLessThan(
                UploadLimits::MAX_ORIGINAL_BYTES,
                $this->bytesReadBy($written, $anchor),
                'Caddy read the body of an upload over the bound',
            );
        }

        if ('aborted' === $ending) {
            $this->assertSame(
                'expired',
                $this->stateOnceEnded($upload),
                'the application aborted the upload whose body ended short',
            );
        }
    }

    /**
     * Caddy logs a request its client cut as soon as the client is gone, while PHP may still be ending the upload, so
     * the state is read until the upload has left `streaming`. The bound is far below the lease that a sweep would
     * need to expire it, so only the request itself can satisfy this.
     */
    private function stateOnceEnded(string $upload): mixed
    {
        $state = $this->rows->stateOf($upload);

        for (
            $waited = 0;
            'streaming' === $state && $waited < self::ENDING_TIMEOUT_MICROSECONDS;
            $waited += self::ENDING_POLL_MICROSECONDS
        ) {
            \usleep(self::ENDING_POLL_MICROSECONDS);
            $state = $this->rows->stateOf($upload);
        }

        return $state;
    }

    private function declare(int $size): string
    {
        [$status, $body] = $this->request('POST', '/api/v1/documents/uploads', \json_encode([
            'size' => $size,
            'retentionReason' => 'technical-file',
            'legalBasis' => 'contract',
        ]) ?: '');
        $this->assertSame(201, $status, $body);
        $decoded = \json_decode($body, true);
        $this->assertIsArray($decoded);
        $id = Dig::string($decoded, 'data', 'id');
        $this->intents[] = $id;

        return $id;
    }

    /**
     * @param non-empty-string $method
     *
     * @return array{int, string} the status and the body of a JSON request through Caddy, on the probe's session
     */
    private function request(string $method, string $path, string $json): array
    {
        $handle = $this->handle(self::ORIGIN . $path);
        \curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_POSTFIELDS => $json,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Origin: ' . self::ORIGIN],
        ]);
        $body = \curl_exec($handle);

        return [\curl_getinfo($handle, CURLINFO_RESPONSE_CODE), \is_string($body) ? $body : ''];
    }

    /**
     * @param non-empty-string $anchor
     *
     * @return int the status Caddy answered, or 0 when the probe itself ended the exchange
     *
     * @SuppressWarnings("PHPMD.UnusedFormalParameter") the read callback's signature is curl's
     */
    private function put(string $upload, string $name, string $anchor, string $ending, string $token): int
    {
        $handle = $this->handle(\sprintf(
            '%s/api/v1/documents/uploads/%s/content?filename=%s',
            self::ORIGIN,
            $upload,
            \rawurlencode($name),
        ));

        $length = match ($ending) {
            'completed', 'gone' => self::OVER_ONE_MEGABYTE,
            'aborted', 'refused and aborted' => self::ABORTED_SIZE,
            'refused slowly' => self::SLOW_REFUSED_SIZE,
            default => UploadLimits::MAX_ORIGINAL_BYTES + 1,
        };
        $isCut = \in_array($ending, self::CUT_BY_THE_CLIENT, true);
        $abortAfter = $isCut ? self::ABORT_AFTER_BYTES : PHP_INT_MAX;
        $sent = 0;

        // `$curl` and `$stream` are the callback's fixed signature.
        $feed = static function (
            CurlHandle $curl,
            mixed $stream,
            int $want,
        ) use (
            &$sent,
            $length,
            $abortAfter,
            $token,
        ): string {
            // Stop feeding the declared length: the client times out below and closes mid-body.
            if ($sent >= $abortAfter) {
                return '';
            }

            $chunk = \max(0, \min($want, $length - $sent));
            $offset = $sent % \strlen($token);
            $sent += $chunk;

            // The probe's own token, repeated: a spool of this request is recognisable by its first bytes.
            return \substr(\str_repeat($token, \intdiv($offset + $chunk, \strlen($token)) + 1), $offset, $chunk);
        };

        \curl_setopt_array($handle, [
            CURLOPT_UPLOAD => true,
            CURLOPT_CUSTOMREQUEST => 'PUT',
            CURLOPT_INFILESIZE => $length,
            CURLOPT_TIMEOUT => $isCut ? 3 : 120,
            CURLOPT_MAX_SEND_SPEED_LARGE => 'refused slowly' === $ending ? self::SLOW_BYTES_PER_SECOND : 0,
            CURLOPT_USERAGENT => $anchor,
            CURLOPT_HTTPHEADER => ['Content-Type: application/octet-stream', 'Expect:'],
        ]);
        \curl_setopt($handle, CURLOPT_READFUNCTION, $feed);

        // An abort and a server closing under an oversized body are both expected outcomes here.
        $body = \curl_exec($handle);
        $status = \curl_getinfo($handle, CURLINFO_RESPONSE_CODE);

        if (201 === $status && \is_string($body)) {
            $decoded = \json_decode($body, true);

            if (\is_array($decoded)) {
                $this->documents[] = Dig::string($decoded, 'data', 'id');
            }
        }

        return $status;
    }

    private function handle(string $url): CurlHandle
    {
        $handle = \curl_init($url);

        if (!$handle instanceof CurlHandle || null === self::$cookieJar) {
            throw new RuntimeException('Could not initialise the probe.');
        }

        \curl_setopt_array($handle, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_COOKIEFILE => self::$cookieJar,
            CURLOPT_COOKIEJAR => self::$cookieJar,
        ]);

        return $handle;
    }

    private function bytesReadBy(string $written, string $anchor): int
    {
        foreach (\explode("\n", $written) as $line) {
            if (\str_contains($line, $anchor) && 1 === \preg_match('/"bytes_read":(\d+)/', $line, $matches)) {
                return (int) $matches[1];
            }
        }

        $this->fail("The probe's access-log line records no bytes_read.");
    }

    /**
     * No spool of the request may remain in `upload_tmp_dir` once its access-log line exists: the application destroys
     * its plaintext copy of the body as soon as it stops reading it, whatever the outcome.
     */
    private function assertNoSpoolHolds(string $token): void
    {
        $directory = (string) \ini_get('upload_tmp_dir');
        $this->assertDirectoryExists($directory);

        foreach (\glob($directory . '/php*') ?: [] as $spool) {
            $this->assertNotSame(
                $token,
                \file_get_contents($spool, false, null, 0, \strlen($token)),
                "the request's plaintext body is still spooled",
            );
        }
    }
}
