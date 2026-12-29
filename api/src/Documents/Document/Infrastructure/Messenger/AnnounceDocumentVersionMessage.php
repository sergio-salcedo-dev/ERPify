<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Infrastructure\Messenger;

/**
 * A version was filed, and the version it follows. Two document ids and nothing else: neither who filed it nor its
 * name, because the message rests on a persisted transport that no erasure reaches.
 */
final readonly class AnnounceDocumentVersionMessage
{
    public function __construct(
        public string $documentId,
        public string $predecessorId,
    ) {
    }
}
