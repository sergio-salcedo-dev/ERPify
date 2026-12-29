<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Domain\Upload;

use DateTimeImmutable;
use Erpify\Documents\Document\Domain\OwnedRow;

/**
 * What the upload's sweeps ask of every organization's intents and documents at once. Reads only, and candidates only:
 * whatever ends an intent or promotes a document runs for its organization, under the row's lock, and decides again.
 */
interface UploadBacklog
{
    /**
     * Intents the reaper may act on — `Declared` past its TTL, `Streaming` past its lease or deadline, `Expired` — in
     * ascending id after `$afterId` when given, never a `Committed` one. The reaper pages past the ones it could not
     * end.
     *
     * @param list<string> $exceptOrganizations organizations this run has set aside
     *
     * @return list<OwnedRow>
     */
    public function reapCandidates(int $limit, ?string $afterId = null, array $exceptOrganizations = []): array;

    /**
     * `Received` documents with `promoted_at` NULL created at least `$olderThanSeconds` ago, ascending by id after
     * `$afterId` when given. The roll-forward pages past the ones it could not promote.
     *
     * @param list<string> $exceptOrganizations organizations this run has set aside
     *
     * @return list<OwnedRow>
     */
    public function awaitingPromotion(
        int $olderThanSeconds,
        int $limit,
        ?string $afterId = null,
        array $exceptOrganizations = [],
    ): array;

    /**
     * `Committed` intents committed before `$cutoff`, oldest first.
     *
     * @param list<string> $exceptOrganizations organizations this run has set aside
     *
     * @return list<OwnedRow>
     */
    public function committedBefore(DateTimeImmutable $cutoff, int $limit, array $exceptOrganizations = []): array;

    /** Whether a document, or an intent in `Declared` or `Streaming`, of any organization holds the scope. */
    public function accountsForScope(string $scopeId): bool;
}
