<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Application\Upload;

/**
 * Has the administrators of the organization in context told that a new version of a document was filed. Called inside
 * the transaction that files it, so a refused filing announces nothing and a filed one is always announced.
 */
interface DocumentVersionAnnouncement
{
    public function announce(string $documentId, string $predecessorId): void;
}
