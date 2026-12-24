<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Application\Preview;

use Erpify\Documents\Document\Domain\Exception\PreviewRendererUnavailable;
use Erpify\Documents\Document\Domain\Preview\PreviewRenderLock;
use Erpify\Shared\Images\Application\CanonicalImageBytes;
use Erpify\Shared\Images\Application\CanonicalImageFinder;
use Erpify\Shared\Images\Application\ReleaseDerivatives;
use Erpify\Shared\Images\Domain\DerivativeOrigin;
use Erpify\Shared\Images\Domain\Read\ImageNotAvailable;
use Psr\Log\LoggerInterface;

/**
 * The pages already kept for a document, read through the images module's own door for dependent images.
 *
 * **A kept page whose bytes are gone is released, not served and not left.** Its row would otherwise stand for
 * ever: the unique constraint refuses a second rendering of the page, and the orphan sweep ignores a derivative of a
 * live document. So on the storage's CONFIRMED absence — never on a fault a retry may clear, and never on a digest
 * mismatch, which is an integrity alarm and stays one — this context, the owner, asks for the release of the
 * document's derivatives through the path its erasure uses, under the render lock so no render races it, and the
 * caller is told to come back: the next view after the release has run renders the page again. The request covers
 * every kept page of the document, because the images module releases by origin; the others are re-rendered when
 * somebody asks for them.
 */
final readonly class KeptPages
{
    public function __construct(
        private CanonicalImageFinder $images,
        private ReleaseDerivatives $releaseDerivatives,
        private PreviewRenderLock $renderLock,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @throws PreviewRendererUnavailable when the kept page's bytes are gone and its release was requested
     *
     * @return CanonicalImageBytes|null null when the page was never kept
     */
    public function find(DerivativeOrigin $origin, int $page): ?CanonicalImageBytes
    {
        try {
            return $this->images->findDerivative($origin, $page);
        } catch (ImageNotAvailable) {
            $this->renderLock->whileHolding($origin->id, fn (): int => $this->releaseDerivatives->of($origin));

            $this->logger->error('A kept document page had no bytes and its release was requested.', [
                'documentId' => $origin->id,
                'page' => $page,
            ]);

            throw PreviewRendererUnavailable::create();
        }
    }
}
