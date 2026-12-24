<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Documents\Document;

use Erpify\Documents\Document\Domain\Exception\PreviewPageNotFound;
use Erpify\Documents\Document\Domain\Exception\PreviewRendererUnavailable;
use Erpify\Documents\Document\Domain\Exception\PreviewUnavailable;
use Erpify\Documents\Document\Domain\Preview\PreviewPolicy;
use Erpify\Documents\Document\Infrastructure\Preview\SidecarPageRenderer;
use Erpify\Documents\Document\Infrastructure\Preview\SidecarPageRendering;
use Erpify\Shared\Images\Domain\ImageProcessor;
use Erpify\Tests\Double\Renderer\SamplePdf;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Throwable;

/**
 * The adapter against the REAL sidecar, which is the only place poppler, the server's limits and the wire protocol
 * can be shown to agree with what `DocumentRendererGateTest` reads in the files. Opt-in: it needs the `renderer`
 * compose profile built and up, so `make php.renderer.integration` starts it, sets `RUN_RENDERER_INTEGRATION` and
 * runs this group. Without that variable every case is skipped, and the default suite never reaches a network
 * renderer.
 *
 * @internal
 */
#[Group('renderer')]
#[CoversClass(SidecarPageRenderer::class)]
#[CoversClass(SidecarPageRendering::class)]
final class SidecarPageRendererIntegrationTest extends KernelTestCase
{
    private SidecarPageRenderer $renderer;

    protected function setUp(): void
    {
        if ('1' !== \getenv('RUN_RENDERER_INTEGRATION')) {
            $this->markTestSkipped('Opt-in: run `make php.renderer.integration` (builds and starts the renderer).');
        }

        $address = \getenv('DOCUMENTS_RENDERER_ADDRESS');
        $this->renderer = new SidecarPageRenderer(
            \is_string($address) && '' !== $address ? $address : 'tcp://renderer:3320',
        );
    }

    #[Test]
    public function eachPageOfARealPdfComesBackAsADifferentPngWithinTheScaleBound(): void
    {
        $pdf = SamplePdf::withPages(3);

        $first = $this->render($pdf, 1);
        $third = $this->render($pdf, 3);

        foreach ([$first, $third] as $page) {
            $size = \getimagesizefromstring($page);
            $this->assertIsArray($size);
            $this->assertSame('image/png', $size['mime']);
            $this->assertSame(1600, \max($size[0], $size[1]), 'the long side is the scale bound');
            $this->assertLessThanOrEqual(PreviewPolicy::MAX_RENDERED_BYTES, \strlen($page));
        }

        $this->assertNotSame($first, $third);
    }

    #[Test]
    public function theImagesPipelineTakesWhatTheRendererAnswers(): void
    {
        $processor = self::getContainer()->get(ImageProcessor::class);
        $this->assertInstanceOf(ImageProcessor::class, $processor);

        $canonical = $processor->process($this->render(SamplePdf::withPages(1), 1), 'image/png');

        $this->assertSame(1600, \max($canonical->width, $canonical->height));
        $this->assertStringStartsWith('image/', $canonical->mediaType);
    }

    #[Test]
    public function aPagePastTheLastOneIsItsOwnAnswer(): void
    {
        $this->assertInstanceOf(
            PreviewPageNotFound::class,
            $this->thrownBy(fn (): string => $this->render(SamplePdf::withPages(2), 3)),
        );
    }

    #[Test]
    public function bytesThatStartLikeAPdfAndAreNotOneHaveNoPreview(): void
    {
        $thrown = $this->thrownBy(fn (): string => $this->render("%PDF-1.7\n" . \random_bytes(50_000), 1));

        $this->assertInstanceOf(PreviewUnavailable::class, $thrown);
        $this->assertSame(PreviewUnavailable::REASON_NOT_RENDERABLE, $thrown->reason());
    }

    #[Test]
    public function aPageWhoseGeometryIsAbsurdIsStillRenderedWithinTheScaleBound(): void
    {
        // A 200-inch square page: at any fixed resolution it would be hundreds of megapixels.
        $pdf = \str_replace('[0 0 595 842]', '[0 0 14400 14400]', SamplePdf::withPages(1));

        $size = \getimagesizefromstring($this->render($pdf, 1));

        $this->assertIsArray($size);
        $this->assertSame([1600, 1600], [$size[0], $size[1]]);
    }

    #[Test]
    public function aLargeOriginalIsTakenWholeAndRendered(): void
    {
        // Padding after `%%EOF` is ignored by the parser: 30 MiB travel, the page still renders.
        $pdf = SamplePdf::withPages(1) . \str_repeat("\n", 30 * 1_048_576);

        $this->assertIsArray(\getimagesizefromstring($this->render($pdf, 1)));
    }

    #[Test]
    public function anAbandonedExchangeLeavesTheRendererAbleToServeTheNextOne(): void
    {
        $pdf = SamplePdf::withPages(1);

        for ($attempt = 0; $attempt < 6; ++$attempt) {
            $rendering = $this->renderer->open(1, \strlen($pdf));
            $rendering->write(\substr($pdf, 0, 100));
            $rendering->abandon();
        }

        // A slot is given back when the server reads the end of the connection, which is not instantaneous.
        \usleep(500_000);

        $this->assertIsArray(
            \getimagesizefromstring($this->render($pdf, 1)),
            'an abandoned render gave its slot back',
        );
    }

    #[Test]
    public function peersThatNeverFinishSendingHoldNoRendererAndAreBoundedInNumber(): void
    {
        $pdf = SamplePdf::withPages(1);
        $held = [];

        try {
            // Three exchanges that sent their header and ten bytes, and then nothing.
            for ($peer = 0; $peer < 3; ++$peer) {
                $held[] = $rendering = $this->renderer->open(1, \strlen($pdf));
                $rendering->write(\substr($pdf, 0, 10));
            }

            \usleep(200_000);

            // Every body slot is taken, so a fourth original is refused at once rather than queued.
            $fourth = $this->renderer->open(1, \strlen($pdf));
            $fourth->write($pdf);
            $this->assertInstanceOf(PreviewRendererUnavailable::class, $this->thrownBy($fourth->render(...)));

            // One of them finishes: it renders, because the two still stalled never took a renderer.
            $first = \array_shift($held);
            $this->assertTrue($first->write(\substr($pdf, 10)));
            $this->assertIsArray(\getimagesizefromstring($first->render()));
        } finally {
            foreach ($held as $rendering) {
                $rendering->abandon();
            }
        }
    }

    #[Test]
    public function aTitleCanNeitherHideNorForgeThePageCount(): void
    {
        // Long enough to push poppler's own fields far past any prefix of the output.
        $hidden = SamplePdf::withPages(2, \str_repeat('A', 200_000));
        $this->assertIsArray(\getimagesizefromstring($this->render($hidden, 2)));
        $this->assertInstanceOf(
            PreviewPageNotFound::class,
            $this->thrownBy(fn (): string => $this->render($hidden, 3)),
        );

        // A title that says the document has one page: its third page still renders.
        $fewer = SamplePdf::withPages(3, "x\nPages:          1\n" . \str_repeat('A', 70_000));
        $this->assertIsArray(\getimagesizefromstring($this->render($fewer, 3)));

        // A title that says it has more pages than it does, or a count no integer holds: page 2 of 1 is no page.
        foreach (["x\nPages:          9\n", "x\nPages:          " . \str_repeat('9', 5_000) . "\n"] as $title) {
            $this->assertInstanceOf(
                PreviewPageNotFound::class,
                $this->thrownBy(fn (): string => $this->render(SamplePdf::withPages(1, $title), 2)),
            );
        }

        $this->assertIsArray(
            \getimagesizefromstring($this->render(SamplePdf::withPages(1), 1)),
            'and the server still answers afterwards',
        );
    }

    private function render(string $pdf, int $page): string
    {
        $rendering = $this->renderer->open($page, \strlen($pdf));

        try {
            foreach (\str_split($pdf, 65_536) as $chunk) {
                $this->assertTrue($rendering->write($chunk));
            }

            return $rendering->render();
        } finally {
            $rendering->abandon();
        }
    }

    private function thrownBy(callable $call): ?Throwable
    {
        try {
            $call();
        } catch (Throwable $throwable) {
            return $throwable;
        }

        return null;
    }
}
