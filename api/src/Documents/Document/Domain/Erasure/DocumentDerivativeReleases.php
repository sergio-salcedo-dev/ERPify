<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Domain\Erasure;

/**
 * The release of an erased document's derivatives, on `document`: when one was last requested, and when a re-query
 * confirmed none is left. Apart from {@see DocumentErasures}, whose statements are the erasure itself, because this
 * runs after it, on its own schedule, and decides nothing about the erasure. The rows that still owe a release come
 * from {@see DerivativeReleaseBacklog}.
 */
interface DocumentDerivativeReleases
{
    /**
     * Records that the release of the row's derivatives was requested now.
     */
    public function markDerivativesRequested(string $organizationId, string $documentId): bool;

    /**
     * Records that no image derives from the row any more. Only an `Erased` row whose marker is still empty takes it,
     * so a repeat reports false and changes nothing.
     */
    public function markDerivativesReleased(string $organizationId, string $documentId): bool;
}
