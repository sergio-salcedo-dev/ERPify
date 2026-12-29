<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use CurlHandle;
use CurlMultiHandle;
use Erpify\Tests\Functional\Shared\Monitoring\DevStackLogs;
use Erpify\Tests\Functional\Shared\Monitoring\DevStackUploadRows;
use Erpify\Tests\Support\Dig;
use Override;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The avatar `PUT`, sent through the RUNNING Caddy: what the Caddyfile does to an image body, which no kernel test
 * can show because the kernel never runs a Caddy directive.
 *
 * Three facts. The first two are each the reason a matcher exists:
 *  - a valid image over 1 MB is stored whole and answered `200`, so the 1 MB bound every other route carries is NOT
 *    applied to an image write (`@imageWrite` lifts it to `erpify.images.max_input_bytes`);
 *  - a body that ends short of its declared length is a `400` and stores nothing, so a truncated image is never filed:
 *    FrankenPHP raises an exception from the read and answers the request itself.
 *
 *  - a write that lets go of the browser's session while it reads, answered after that session was replaced, says
 *    nothing of the session cookie: the framework had started another one, and only a real server and its session files
 *    show it.
 *
 * The avatar is the e2e administrator's OWN, which is the only one anybody may write: the probe signs in as that
 * identity, sets its avatar through the API and removes it through the API afterwards, which queues the release of the
 * image. What a write leaves stays, like the session event: its `UserAvatar` audit rows and the identity's
 * `updated_at`. No other row
 * is touched ({@see DevStackUploadRows}).
 *
 * **What a green does NOT prove.** It observes the development Caddy, not the prod image. The cut body is a client that
 * stops sending (a body whose declared length is over the bound is a `413` before PHP runs), and its `400` is read from
 * the access log, because that client is gone before any answer.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversNothing]
final class UserAvatarThroughCaddyTest extends TestCase
{
    private const string ORIGIN = 'https://localhost';

    private const int SHORT_BODY_BYTES = 65_536;

    private const int DECLARED_BYTES = 1_500_000;

    /** @var non-empty-string|null */
    private static ?string $cookieJar = null;

    private static ?string $session = null;

    private static ?string $userId = null;

    public static function setUpBeforeClass(): void
    {
        DevStackUploadRows::prepare();

        $jar = \tempnam(\sys_get_temp_dir(), 'user-avatar-probe');
        self::$cookieJar = \is_string($jar) ? $jar : null;
        self::$session = DevStackUploadRows::signIn((string) self::$cookieJar);
    }

    private function ownId(): string
    {
        if (null === self::$userId) {
            [$status, $body] = $this->get('/api/v1/me');
            $this->assertSame(200, $status, $body);
            self::$userId = Dig::string(\json_decode($body, true), 'data', 'id');
        }

        return self::$userId;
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
        if (!\function_exists('imagecreatetruecolor')) {
            $this->fail('GD is needed to build an image over 1 MB; the php image installs it.');
        }

        $this->removeAvatar();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        $this->removeAvatar();
    }

    private function removeAvatar(): void
    {
        [$status, $body] = $this->json('DELETE', '/api/v1/backoffice/users/' . $this->ownId() . '/avatar', null);

        if (204 !== $status) {
            $this->fail(\sprintf('The probe could not clear the avatar it set (%d): %s', $status, $body));
        }
    }

    #[Test]
    public function anImageOverOneMegabyteIsStoredWholeAndServedBack(): void
    {
        $image = $this->noisePng(900);
        $this->assertGreaterThan(1_000_000, \strlen($image), 'the probe must exceed the generic 1 MB bound');
        $this->assertLessThanOrEqual(2 * 1024 * 1024 + 700_000, \strlen($image));

        [$status, $body] = $this->putAvatar($image);

        $this->assertSame(200, $status, 'the 1 MB bound was applied to an image write: ' . $body);
        $imageId = Dig::string(\json_decode($body, true), 'imageId');

        [$read, , $contentType] = $this->get('/api/v1/backoffice/users/' . $this->ownId() . '/avatar');
        $this->assertSame(200, $read, 'what was stored is served back by the owner route');
        $this->assertStringStartsWith('image/', $contentType);
        $this->assertNotSame('', $imageId);

        [, $detail] = $this->get('/api/v1/backoffice/users/' . $this->ownId());
        $this->assertTrue(Dig::value(\json_decode($detail, true), 'data', 'hasAvatar'));
        $this->assertStringNotContainsString($imageId, $detail, "the image id never reaches a response but the PUT's");
    }

    #[Test]
    public function aBodyThatEndsShortOfItsDeclaredLengthIsA400AndStoresNothing(): void
    {
        $rows = new DevStackUploadRows();
        $before = $rows->imageIds();
        $anchor = 'avatar-cut-' . \bin2hex(\random_bytes(8));
        $position = DevStackLogs::accessLogPosition();

        $this->putShortBody($anchor);

        $written = DevStackLogs::accessLogWrittenSince($position, $anchor);
        $this->assertSame(400, $this->statusLoggedFor($written, $anchor), 'a cut image body is refused');
        // The dev worker may drain an earlier probe's released avatar meanwhile, so the set may shrink; it must
        // not grow.
        $this->assertSame([], \array_diff($rows->imageIds(), $before), 'a truncated image was filed');

        [, $detail] = $this->get('/api/v1/backoffice/users/' . $this->ownId());
        $this->assertFalse(Dig::value(\json_decode($detail, true), 'data', 'hasAvatar'));
    }

    #[Test]
    public function anAnswerThatComesAfterAnotherSignInLeavesTheGoodCookieAlone(): void
    {
        $said = '';
        $upload = $this->uploadInCourse($this->noisePng(40), $said);
        $running = \curl_multi_init();
        \curl_multi_add_handle($running, $upload);
        $this->drive($running, 1.0);

        $replaced = (string) self::$session;
        self::$session = DevStackUploadRows::signIn((string) self::$cookieJar);
        DevStackUploadRows::forgetSession($replaced);

        \curl_pause($upload, CURLPAUSE_CONT);
        $this->drive($running, 20.0);

        $code = \curl_getinfo($upload, CURLINFO_RESPONSE_CODE);
        $this->assertSame(200, $code, 'the upload was not under way: ' . $said);
        $this->assertStringNotContainsStringIgnoringCase('set-cookie: PHPSESSID', $said);
        [$status] = $this->get('/api/v1/me');
        $this->assertSame(200, $status);
    }

    /**
     * Sends its body but for the end, and waits to be told to go on. It has the cookie of now, and no jar to write to.
     *
     * @SuppressWarnings("PHPMD.UnusedFormalParameter") curl hands its own handle first
     */
    private function uploadInCourse(string $image, string &$said): CurlHandle
    {
        $upload = $this->handle(self::ORIGIN . '/api/v1/backoffice/users/' . $this->ownId() . '/avatar');
        $sent = 0;
        $paused = false;
        \curl_setopt_array($upload, [
            CURLOPT_COOKIEJAR => '/dev/null',
            CURLOPT_UPLOAD => true,
            CURLOPT_INFILESIZE => \strlen($image),
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => ['Content-Type: image/png', 'Origin: ' . self::ORIGIN, 'Expect:'],
            CURLOPT_HEADERFUNCTION => static function (CurlHandle $curl, string $line) use (&$said): int {
                $said .= $line;

                return \strlen($line);
            },
            CURLOPT_READFUNCTION => static function () use ($image, &$sent, &$paused): int|string {
                if (!$paused && $sent > 0) {
                    $paused = true;

                    return CURL_READFUNC_PAUSE;
                }

                $chunk = \substr($image, $sent, 1_000);
                $sent += \strlen($chunk);

                return $chunk;
            },
        ]);

        return $upload;
    }

    private function drive(CurlMultiHandle $running, float $seconds): void
    {
        $until = \microtime(true) + $seconds;

        do {
            \curl_multi_exec($running, $active);
            \curl_multi_select($running, 0.05);
        } while ($active > 0 && \microtime(true) < $until);
    }

    /**
     * @return array{int, string}
     */
    private function putAvatar(string $image): array
    {
        $handle = $this->handle(self::ORIGIN . '/api/v1/backoffice/users/' . $this->ownId() . '/avatar');
        \curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => 'PUT',
            CURLOPT_POSTFIELDS => $image,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_HTTPHEADER => ['Content-Type: image/png', 'Origin: ' . self::ORIGIN, 'Expect:'],
        ]);
        $body = \curl_exec($handle);

        return [\curl_getinfo($handle, CURLINFO_RESPONSE_CODE), \is_string($body) ? $body : ''];
    }

    /**
     * Declares more than it sends and then stops, so the body ends short of its declared length.
     *
     * @param non-empty-string $anchor
     *
     * @SuppressWarnings("PHPMD.UnusedFormalParameter") the read callback's signature is curl's
     */
    private function putShortBody(string $anchor): void
    {
        $sent = 0;
        $handle = $this->handle(self::ORIGIN . '/api/v1/backoffice/users/' . $this->ownId() . '/avatar');
        \curl_setopt_array($handle, [
            CURLOPT_UPLOAD => true,
            CURLOPT_CUSTOMREQUEST => 'PUT',
            CURLOPT_INFILESIZE => self::DECLARED_BYTES,
            CURLOPT_TIMEOUT => 3,
            CURLOPT_USERAGENT => $anchor,
            CURLOPT_HTTPHEADER => ['Content-Type: image/png', 'Origin: ' . self::ORIGIN, 'Expect:'],
        ]);
        $feed = static function (CurlHandle $curl, mixed $stream, int $want) use (&$sent): string {
            $chunk = \max(0, \min($want, self::SHORT_BODY_BYTES - $sent));
            $sent += $chunk;

            return \str_repeat("\x89", $chunk);
        };
        \curl_setopt($handle, CURLOPT_READFUNCTION, $feed);

        \curl_exec($handle);
    }

    private function statusLoggedFor(string $written, string $anchor): int
    {
        foreach (\explode("\n", $written) as $line) {
            if (\str_contains($line, $anchor) && 1 === \preg_match('/"status":(\d+)/', $line, $matches)) {
                return (int) $matches[1];
            }
        }

        $this->fail("The probe's access-log line records no status.");
    }

    /**
     * An incompressible truecolor image: noise defeats PNG's deflate, so the file is close to its raw size.
     *
     * @param int<1, max> $side
     */
    private function noisePng(int $side): string
    {
        $image = \imagecreatetruecolor($side, $side);
        $this->assertNotFalse($image);

        for ($y = 0; $y < $side; ++$y) {
            for ($x = 0; $x < $side; ++$x) {
                $colour = (\random_int(0, 255) << 16) | (\random_int(0, 255) << 8) | \random_int(0, 255);
                \imagesetpixel($image, $x, $y, $colour);
            }
        }

        \ob_start();
        \imagepng($image, null, 0);

        return (string) \ob_get_clean();
    }

    /**
     * @param non-empty-string          $method
     * @param array<string, mixed>|null $payload
     *
     * @return array{int, string}
     */
    private function json(string $method, string $path, ?array $payload): array
    {
        $handle = $this->handle(self::ORIGIN . $path);
        \curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_POSTFIELDS => null === $payload ? '' : (string) \json_encode($payload),
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Accept: application/json',
                'Origin: ' . self::ORIGIN,
            ],
        ]);
        $body = \curl_exec($handle);

        return [\curl_getinfo($handle, CURLINFO_RESPONSE_CODE), \is_string($body) ? $body : ''];
    }

    /**
     * @return array{int, string, string}
     */
    private function get(string $path): array
    {
        $handle = $this->handle(self::ORIGIN . $path);
        \curl_setopt($handle, CURLOPT_HTTPHEADER, ['Accept: application/json']);
        $body = \curl_exec($handle);

        return [
            \curl_getinfo($handle, CURLINFO_RESPONSE_CODE),
            \is_string($body) ? $body : '',
            (string) \curl_getinfo($handle, CURLINFO_CONTENT_TYPE),
        ];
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
}
