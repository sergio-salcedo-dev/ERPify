<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Domain\Erasure;

/**
 * What the erasure's sweeps ask of every organization's documents at once: which sealed objects are still owed a
 * deletion, and whose document an encryption scope is. Reads only. A row it names is a candidate: the statement that
 * marks it runs for its organization and decides again.
 */
interface DocumentErasureBacklog
{
    /**
     * `Erased` rows whose sealed object has not been confirmed deleted, ascending by id after `$afterId` when given.
     *
     * @param list<string> $exceptOrganizations organizations this run has set aside
     *
     * @return list<ErasedObject>
     */
    public function awaitingObjectDeletion(
        int $limit,
        ?string $afterId = null,
        array $exceptOrganizations = [],
    ): array;

    /**
     * Ids of `Erased` rows whose object is still not confirmed deleted although the erasure was recorded, and any
     * restore reopened it, at least `$olderThanSeconds` ago: the sealed bytes of a document the system said it erased.
     *
     * @return list<string>
     */
    public function objectsOverdue(int $olderThanSeconds, int $limit): array;

    /**
     * Whose scope this is: the organization of the document that holds it or, when there is no document, of the upload
     * intent that does. Null when neither exists, and then no organization has anything of it left but a key.
     */
    public function ownerOfScope(string $scopeId): ?ScopeOwner;
}
