<?php

declare(strict_types=1);

namespace Erpify\Shared\Privacy\Application;

/**
 * A {@see PersonReferenceSource} whose rows belong each to one organization, and which can say whom the rows of one of
 * them still name.
 *
 * An account may outlive the time a person spends in one organization, so asking whether the identity is gone does not
 * find what that organization failed to erase. The person's context asks this instead and compares it with who the
 * organization has.
 */
interface OrganizationPersonReferenceSource extends PersonReferenceSource
{
    /**
     * As {@see PersonReferenceSource::retainedPersonIds()}, over the rows of one organization alone.
     *
     * @return list<string> distinct and ordered, empty when they name nobody
     */
    public function retainedPersonIdsIn(string $organizationId): array;
}
