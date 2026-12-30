<?php

declare(strict_types=1);

namespace Erpify\Shared\Audit\Application;

/**
 * Whom the audit trail of each organization still names by their real id, on either axis: the detective half of an
 * erasure that reached the rows of one organization alone. The trail lists them; whether the organization has a reason
 * to name them is the owning context's to say, as with {@see PersonResourceReferences}.
 *
 * The rows of no organization are not in it. It is not for a request: it reads every organization's trail.
 */
interface PeopleNamedByOrganization
{
    /**
     * @param non-empty-list<string> $personTypes the resource types whose id is a person's
     *
     * @return array<string, list<string>> distinct ids by organization
     */
    public function asResource(array $personTypes): array;

    /**
     * @return array<string, list<string>> distinct ids by organization
     */
    public function asActor(): array;
}
