<?php

declare(strict_types=1);

namespace Erpify\Tests\Double\Renderer;

use Closure;
use Erpify\Documents\Document\Domain\Exception\PreviewRendererUnavailable;
use Erpify\Documents\Document\Domain\Preview\PageRenderer;
use Erpify\Documents\Document\Domain\Preview\PageRendering;
use Override;
use RuntimeException;

/**
 * The renderer double dev and test bind: it answers a small PNG that names the page, for a document it is told has
 * {@see $pages} pages, and it can be scripted into every other ending the real renderer has. It keeps a count of what
 * it was sent and nothing of the bytes themselves.
 *
 * State is static on purpose, for the reason {@see \Erpify\Tests\Double\Scanner\FakeMalwareScanner} gives: the kernel
 * reboots between requests and the container instance a scenario scripted is not the one that renders.
 */
final class FakePageRenderer implements PageRenderer
{
    /** How renders end: `normal`, `down` (unreachable), `not-renderable`, `limit`, `garbage` or `refuse-bytes`. */
    private static string $mode = 'normal';

    private static int $pages = 2;

    private static int $opened = 0;

    private static int $rendered = 0;

    private static int $bytesSeen = 0;

    /** @var (Closure(): void)|null */
    private static ?Closure $beforeAnswer = null;

    public static function reset(): void
    {
        self::$mode = 'normal';
        self::$pages = 2;
        self::$opened = 0;
        self::$rendered = 0;
        self::$bytesSeen = 0;
        self::$beforeAnswer = null;
    }

    public static function script(string $mode): void
    {
        self::$mode = $mode;
    }

    public static function documentsHavePages(int $pages): void
    {
        self::$pages = $pages;
    }

    /**
     * Runs `$hook` after the original was committed and before the page is answered: where a test makes something
     * else happen while a render is in flight.
     *
     * @param Closure(): void $hook
     */
    public static function beforeAnswering(Closure $hook): void
    {
        self::$beforeAnswer = $hook;
    }

    public static function opened(): int
    {
        return self::$opened;
    }

    public static function rendered(): int
    {
        return self::$rendered;
    }

    public static function bytesSeen(): int
    {
        return self::$bytesSeen;
    }

    #[Override]
    public function open(int $page, int $sizeBytes): PageRendering
    {
        if ('down' === self::$mode) {
            throw PreviewRendererUnavailable::create();
        }

        ++self::$opened;

        return new FakePageRendering($page, self::$mode, self::$pages, self::$beforeAnswer, self::count(...));
    }

    /** A 120x170 PNG with the page number drawn on it, so two pages are two different images. */
    public static function pageImage(int $page): string
    {
        $image = \imagecreatetruecolor(120, 170);

        if (false === $image) {
            throw new RuntimeException('The fake page could not be drawn.');
        }

        \imagefill($image, 0, 0, (int) \imagecolorallocate($image, 255, 255, 255));
        \imagestring($image, 5, 30, 70, 'Page ' . $page, (int) \imagecolorallocate($image, 0, 0, 0));

        \ob_start();
        \imagepng($image);

        return (string) \ob_get_clean();
    }

    private static function count(int $bytes, bool $rendered): void
    {
        self::$bytesSeen += $bytes;
        self::$rendered += $rendered ? 1 : 0;
    }
}
