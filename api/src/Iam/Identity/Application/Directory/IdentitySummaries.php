<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application\Directory;

/**
 * Published batch read of identity display data — the seam another context consumes to show the people it
 * holds ids for, without importing the identity model, its repository or its tables. One call answers a whole
 * page of ids in one statement, so a consumer paging its own rows never asks once per row.
 *
 * It answers for the ids that exist and is silent about the rest: an id with no identity is absent from the
 * result rather than an error, because what an absent identity means — an erasure the consumer has not yet
 * reconciled, most often — is for the consumer to decide.
 *
 * The caller is responsible for who may see the answer: this port performs no authorization, so it is only
 * reached from a use case behind a route that already demands the users register's permission, or from work that shows
 * the answer to nobody.
 */
interface IdentitySummaries
{
    /**
     * @param list<string> $userIds identity UUIDs, at most one page of them
     *
     * @return array<string, IdentitySummary> keyed by the identity id as stored (lower-case); ids with no
     *                                        identity are absent
     */
    public function forIds(array $userIds): array;
}
