<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Domain\Versioning;

use Erpify\Documents\Document\Domain\Entity\Document;

/**
 * Which documents an actor may file a new version of. Filing a version of a document acts on it without reading it,
 * so the permission to file says nothing about which documents: an actor who may read documents reaches any of them,
 * and one who may not reaches only what it uploaded itself. A caller of the declare states which of the two applies.
 */
enum VersionReach
{
    public static function of(bool $mayReadDocuments): self
    {
        return $mayReadDocuments ? self::AnyDocument : self::OwnUploads;
    }

    public function covers(Document $predecessor, string $actorId): bool
    {
        return self::AnyDocument === $this || $predecessor->wasUploadedBy($actorId);
    }

    case AnyDocument;

    case OwnUploads;
}
