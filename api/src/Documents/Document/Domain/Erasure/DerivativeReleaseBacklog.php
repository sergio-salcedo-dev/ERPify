<?php

declare(strict_types=1);

namespace Erpify\Documents\Document\Domain\Erasure;

use Erpify\Documents\Document\Domain\OwnedRow;

/**
 * What the derivative sweeps ask of every organization's documents at once: which `Erased` rows still owe a release,
 * and whether a document still accounts for its derivatives. Reads only. A row it names is a candidate: the statement
 * that marks it runs for its organization and decides again.
 */
interface DerivativeReleaseBacklog
{
    /**
     * `Erased` rows whose derivatives have not been confirmed released and whose last request, if any, is older than
     * `$rerequestAfterSeconds`, ascending by id after `$afterId` when given. A row the sweep just asked about drops out
     * until the interval passes, so rows that stay pending never crowd the later ones out of a tick.
     *
     * @param list<string> $exceptOrganizations organizations this run has set aside
     *
     * @return list<OwnedRow>
     */
    public function awaitingDerivativeRelease(
        int $rerequestAfterSeconds,
        int $limit,
        ?string $afterId = null,
        array $exceptOrganizations = [],
    ): array;

    /**
     * `Erased` rows whose release was requested within the last `$rerequestAfterSeconds` and is not confirmed yet,
     * ascending by id after `$afterId` when given: the rows the sweep only asks whether anything is left, so a release
     * that already happened is confirmed on the next tick rather than at the next request.
     *
     * @param list<string> $exceptOrganizations organizations this run has set aside
     *
     * @return list<OwnedRow>
     */
    public function awaitingConfirmation(
        int $rerequestAfterSeconds,
        int $limit,
        ?string $afterId = null,
        array $exceptOrganizations = [],
    ): array;

    /**
     * The state of each of `$documentIds` that still has a row, keyed by id, with whether its release was already
     * confirmed — images still carrying the origin of such a row are ones nothing will ask about again. An id with no
     * row is absent.
     *
     * @param list<string> $documentIds
     *
     * @return array<string, array{state: string, releaseConfirmed: bool}>
     */
    public function statesOf(array $documentIds): array;

    /**
     * Ids of `Erased` rows whose derivatives are still not confirmed released although the erasure was recorded, and
     * any restore reopened it, at least `$olderThanSeconds` ago: legible renderings of a document the system said it
     * erased.
     *
     * @return list<string>
     */
    public function derivativesOverdue(int $olderThanSeconds, int $limit): array;
}
