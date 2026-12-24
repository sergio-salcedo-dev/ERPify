<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Application\Preview;

/**
 * One page of a document as a raster image: canonical bytes out of the images pipeline, verified against their row,
 * and the media type that pipeline gave them. Its view was audited before this was handed back.
 */
final readonly class DocumentPreview
{
    public function __construct(
        public string $bytes,
        public string $mediaType,
    ) {
    }
}
