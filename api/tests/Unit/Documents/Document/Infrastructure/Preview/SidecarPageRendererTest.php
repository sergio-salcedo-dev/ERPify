<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Documents\Document\Infrastructure\Preview;

use Erpify\Documents\Document\Domain\Exception\PreviewPageNotFound;
use Erpify\Documents\Document\Domain\Exception\PreviewRendererUnavailable;
use Erpify\Documents\Document\Domain\Exception\PreviewUnavailable;
use Erpify\Documents\Document\Domain\Preview\PageRendering;
use Erpify\Documents\Document\Domain\Preview\PreviewPolicy;
use Erpify\Documents\Document\Infrastructure\Preview\RendererSocket;
use Erpify\Documents\Document\Infrastructure\Preview\SidecarPageRenderer;
use Erpify\Documents\Document\Infrastructure\Preview\SidecarPageRendering;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * The adapter's side of the wire, against a loopback socket this test plays the renderer on: what it sends, and how
 * it reads each answer a renderer can give — including the ones a broken or hostile renderer would. The peer's
 * answer is written before the adapter asks for it, so one process plays both ends without blocking.
 *
 * @internal
 */
#[CoversClass(SidecarPageRenderer::class)]
#[CoversClass(SidecarPageRendering::class)]
#[CoversClass(RendererSocket::class)]
final class SidecarPageRendererTest extends TestCase
{
    /** @var resource */
    private $listener;

    private string $address;

    /** @var resource|null */
    private $peer;

    protected function setUp(): void
    {
        $listener = \stream_socket_server('tcp://127.0.0.1:0');
        $this->assertIsResource($listener);
        $this->listener = $listener;
        $this->address = 'tcp://' . \stream_socket_get_name($listener, false);
    }

    protected function tearDown(): void
    {
        if (\is_resource($this->peer)) {
            \fclose($this->peer);
        }

        \fclose($this->listener);
    }

    #[Test]
    public function itSendsTheHeaderTheOriginalAndTheCommitAndAnswersTheRenderedPage(): void
    {
        $rendering = $this->open(3, 11);
        $this->answer(0, 'the rendered page');

        $this->assertTrue($rendering->write('%PDF-'));
        $this->assertTrue($rendering->write('1.7 ok'));
        $this->assertSame('the rendered page', $rendering->render());

        $this->assertSame(
            'ERPR' . "\x01\x01\x00\x03\x00\x00\x00\x00\x00\x00\x00\x0B" . '%PDF-1.7 ok' . "\x01",
            $this->sent(),
            'magic, version 1, command 1, the page, the length, the original, the commit byte',
        );
    }

    #[Test]
    public function anAbandonedRenderingSendsNoCommitAndClosesTheConnection(): void
    {
        $rendering = $this->open(1, 5);
        $rendering->write('%PDF-');

        $rendering->abandon();
        $rendering->abandon();

        $this->assertStringEndsWith('%PDF-', $this->sent(), 'no commit byte follows the original');
        $this->assertFalse($rendering->write('more'), 'nothing is sent after the end');
        $this->assertInstanceOf(PreviewRendererUnavailable::class, $this->thrownBy($rendering->render(...)));
    }

    #[Test]
    public function aPagePastTheLastOneIsItsOwnAnswer(): void
    {
        $rendering = $this->open(9, 5);
        $this->answer(2, '');

        $this->assertInstanceOf(PreviewPageNotFound::class, $this->thrownBy($rendering->render(...)));
    }

    #[Test]
    #[DataProvider('provideADocumentTheRendererCannotRenderHasNoPreviewAndTheReasonIsKeptCases')]
    public function aDocumentTheRendererCannotRenderHasNoPreviewAndTheReasonIsKept(int $status, string $reason): void
    {
        $rendering = $this->open(1, 5);
        $this->answer($status, '');

        $thrown = $this->thrownBy($rendering->render(...));

        $this->assertInstanceOf(PreviewUnavailable::class, $thrown);
        $this->assertSame($reason, $thrown->reason());
    }

    /**
     * @return iterable<string, array{int, string}>
     */
    public static function provideADocumentTheRendererCannotRenderHasNoPreviewAndTheReasonIsKeptCases(): iterable
    {
        yield 'not renderable' => [3, PreviewUnavailable::REASON_NOT_RENDERABLE];
        yield 'a limit was passed' => [4, PreviewUnavailable::REASON_LIMIT_EXCEEDED];
    }

    #[Test]
    #[DataProvider('provideAnythingElseTheRendererSaysIsAnOutageCases')]
    public function anythingElseTheRendererSaysIsAnOutage(string $answer): void
    {
        $rendering = $this->open(1, 5);
        \fwrite($this->peer(), $answer);
        \fclose($this->peer());

        $this->assertInstanceOf(PreviewRendererUnavailable::class, $this->thrownBy($rendering->render(...)));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAnythingElseTheRendererSaysIsAnOutageCases(): iterable
    {
        yield 'busy' => ["ERPA\x05\x00\x00\x00\x00"];
        yield 'a request it refuses' => ["ERPA\x06\x00\x00\x00\x00"];
        yield 'a status nobody defined' => ["ERPA\x63\x00\x00\x00\x00"];
        yield 'a pong where a page was asked' => ["ERPA\x01\x00\x00\x00\x00"];
        yield 'another protocol' => ["HTTP/1.1 200 OK\r\n\r\n"];
        yield 'nothing at all' => [''];
        yield 'half a header' => ['ERPA'];
        yield 'a page with no bytes' => ["ERPA\x00\x00\x00\x00\x00"];
        yield 'a body shorter than its length' => ["ERPA\x00\x00\x00\x00\x09short"];
        yield 'a page past the largest one' => [
            "ERPA\x00" . \pack('N', PreviewPolicy::MAX_RENDERED_BYTES + 1) . 'x',
        ];
    }

    #[Test]
    public function aRequestOutsideTheRenderersBoundsNeverOpensASocket(): void
    {
        $renderer = new SidecarPageRenderer($this->address);

        $outside = [[0, 5], [PreviewPolicy::MAX_PAGES + 1, 5], [1, 0], [1, PreviewPolicy::MAX_INPUT_BYTES + 1]];

        foreach ($outside as $case) {
            $this->assertInstanceOf(
                PreviewRendererUnavailable::class,
                $this->thrownBy(static fn (): PageRendering => $renderer->open(...$case)),
            );
        }

        \stream_set_blocking($this->listener, false);
        $pending = [$this->listener];
        $none = null;
        $this->assertSame(0, \stream_select($pending, $none, $none, 0), 'nobody connected');
    }

    #[Test]
    public function aRendererNobodyListensOnIsUnavailableAndTheAddressStaysOutOfTheMessage(): void
    {
        $address = $this->address;
        \fclose($this->listener);
        $this->listener = \fopen('php://memory', 'r') ?: $this->fail('no stand-in stream');

        $thrown = $this->thrownBy(static fn (): PageRendering => (new SidecarPageRenderer($address))->open(1, 5));

        $this->assertInstanceOf(PreviewRendererUnavailable::class, $thrown);
        $this->assertStringNotContainsString('127.0.0.1', $thrown->getMessage());
    }

    private function open(int $page, int $sizeBytes): PageRendering
    {
        $rendering = (new SidecarPageRenderer($this->address))->open($page, $sizeBytes);
        $peer = \stream_socket_accept($this->listener, 2);
        $this->assertIsResource($peer);
        $this->peer = $peer;

        return $rendering;
    }

    /**
     * @return resource
     */
    private function peer()
    {
        $this->assertIsResource($this->peer);

        return $this->peer;
    }

    private function answer(int $status, string $body): void
    {
        \fwrite($this->peer(), 'ERPA' . \pack('CN', $status, \strlen($body)) . $body);
    }

    /** Everything the adapter wrote, read once it has closed its end. */
    private function sent(): string
    {
        return (string) \stream_get_contents($this->peer());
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
