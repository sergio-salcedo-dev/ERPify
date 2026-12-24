<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Application\Derivative;

use Erpify\Shared\Images\Application\MaterialiseDerivative;
use Erpify\Shared\Images\Application\OriginGuard;
use Erpify\Shared\Images\Domain\Exception\DerivativeOriginNotLive;
use Erpify\Shared\Images\Domain\Exception\ImageProcessingException;
use Erpify\Shared\Images\Domain\ImageId;
use Erpify\Shared\Persistence\Domain\Exception\ConcurrentUniqueWrite;
use SensitiveParameter;

/**
 * The seam a renderer of this context calls to keep a rendering of a document — a page preview, a thumbnail — as an
 * image that dies with it. It is the one way in, so the origin and the guard are this context's, never the caller's.
 *
 * Only a `Ready` document admits a derivative: its content has a clean verdict, and its erasure has not started. An
 * erasure that commits first refuses the derivative; one that commits after finds it through the release sweep.
 */
final readonly class MaterialiseDocumentDerivative
{
    public function __construct(
        private MaterialiseDerivative $materialiseDerivative,
        private OriginGuard $documentOriginGuard,
    ) {
    }

    /**
     * @param int|null $page the page of the document the bytes render, counted from one; a document keeps one
     *                       derivative per page
     *
     * @throws DerivativeOriginNotLive  when the document is absent, not `Ready`, or erased; nothing is kept
     * @throws ConcurrentUniqueWrite    when the document already holds a derivative of `$page`; nothing is kept
     * @throws ImageProcessingException when the bytes are not an image the pipeline takes; nothing is stored
     */
    public function materialise(
        string $documentId,
        #[SensitiveParameter]
        string $bytes,
        ?string $declaredMediaType = null,
        ?int $page = null,
    ): ImageId {
        return $this->materialiseDerivative->materialise(
            DocumentDerivativeOrigin::of($documentId),
            $this->documentOriginGuard,
            $bytes,
            $declaredMediaType,
            $page,
        );
    }
}
