<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Infrastructure\Preview;

use Erpify\Documents\Document\Domain\Exception\PreviewRendererUnavailable;
use Erpify\Documents\Document\Domain\Preview\PageRenderer;
use Erpify\Documents\Document\Domain\Preview\PageRendering;
use Erpify\Documents\Document\Domain\Preview\PreviewPolicy;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The rendering sidecar (compose service `renderer`, `renderer/render_server.py`) over TCP: a sixteen-byte request
 * header — magic, protocol version, command, page, length of the original — then the original, one commit byte, and
 * an answer of magic, status and length-prefixed body. All integers are big-endian.
 *
 * A request outside the renderer's own bounds is refused here, before a socket is opened, so the renderer's
 * `bad-request` answer is only ever a disagreement between the two sides and reads as unavailable. The plaintext
 * travels on the internal Docker network and is not encrypted in transit; the connection carries no credential,
 * because the renderer holds nothing a credential would protect.
 */
#[AsAlias(PageRenderer::class)]
final readonly class SidecarPageRenderer implements PageRenderer
{
    private const string REQUEST_MAGIC = 'ERPR';

    private const int PROTOCOL_VERSION = 1;

    private const int COMMAND_RENDER = 1;

    public function __construct(
        #[Autowire(param: 'documents.renderer.address')]
        private string $address,
    ) {
    }

    #[Override]
    public function open(int $page, int $sizeBytes): PageRendering
    {
        $outOfBounds = $page < 1
            || $page > PreviewPolicy::MAX_PAGES
            || $sizeBytes < 1
            || $sizeBytes > PreviewPolicy::MAX_INPUT_BYTES;

        $socket = $outOfBounds ? null : RendererSocket::open($this->address, PreviewPolicy::CONNECT_TIMEOUT_SECONDS);

        if (!$socket instanceof RendererSocket) {
            throw PreviewRendererUnavailable::create();
        }

        $header = self::REQUEST_MAGIC . \pack('CCnJ', self::PROTOCOL_VERSION, self::COMMAND_RENDER, $page, $sizeBytes);

        if (!$socket->send($header)) {
            $socket->close();

            throw PreviewRendererUnavailable::create();
        }

        return new SidecarPageRendering($socket);
    }
}
