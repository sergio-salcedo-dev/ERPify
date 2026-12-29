<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\Repository\LiveIdentityDirectory;
use Erpify\Shared\Audit\Application\PersonResourceReferences;
use Erpify\Shared\Privacy\Application\OrganizationPersonReferenceSource;
use Erpify\Shared\Privacy\Application\PersonReferenceSource;
use Throwable;

/**
 * The organization axis of {@see ReconcileErasedSubjectReferences}. That one finds the ids no identity backs; this one
 * finds the ids of people who exist, in the rows of an organization that does not have them. Somebody removed from one
 * organization keeps their account while another has them, so nothing the other control asks would notice that the
 * removal left a row behind.
 *
 * It reads the sources that can answer for one organization, and the audit trail's resource axis. The membership is not
 * one of them, since it is what says whom an organization has, and neither is the schedule of the re-sweeps, which
 * names on purpose somebody who left.
 *
 * The reads are not one snapshot: somebody removed between two of them may be reported once and not on the next run.
 */
final readonly class ReconcilePeopleOfOrganizations
{
    /** As {@see ReconcileErasedSubjectReferences} names it. */
    private const string AUDIT_RESOURCE_AXIS = 'audit_log.resource_id';

    /**
     * @param iterable<PersonReferenceSource> $personReferenceSources
     */
    public function __construct(
        private PeopleOfEveryOrganization $people,
        private PersonResourceReferences $auditReferences,
        private iterable $personReferenceSources,
        private LiveIdentityDirectory $identities,
    ) {
    }

    /**
     * @throws PersonReferenceProbeFailed when a read fails, so no verdict is reached
     */
    public function strays(): StrayPersonReferences
    {
        try {
            $strays = [];

            foreach ($this->people->organizationIds() as $organizationId) {
                $strays[$organizationId] = $this->straysOf($organizationId);
            }

            return new StrayPersonReferences(\array_filter($strays));
        } catch (Throwable $throwable) {
            throw PersonReferenceProbeFailed::reading('the people of each organization', $throwable);
        }
    }

    /**
     * @return array<string, non-empty-list<string>>
     */
    private function straysOf(string $organizationId): array
    {
        $named = $this->namedBy($organizationId);

        // Whom it has is read after whom it names: somebody who joins in between is then found among its people.
        $its = $this->people->idsOf($organizationId);
        $others = \array_values(\array_unique(\array_diff(\array_merge(...\array_values($named)), $its)));
        $live = [] === $others ? [] : $this->identities->existingIdsAmong($others);
        $strays = [];

        foreach ($named as $axis => $ids) {
            $ofAxis = \array_values(\array_intersect(\array_unique($ids), $live));

            if ([] !== $ofAxis) {
                $strays[$axis] = $ofAxis;
            }
        }

        \ksort($strays);

        return $strays;
    }

    /**
     * @return non-empty-array<string, list<string>>
     */
    private function namedBy(string $organizationId): array
    {
        $named = [self::AUDIT_RESOURCE_AXIS => [
            ...$this->auditReferences->unerasedIdsOfType(
                FulfilIdentityErasure::SUBJECT_RESOURCE_TYPE,
                $organizationId,
            ),
            ...$this->auditReferences->unerasedIdsOfType(FulfilIdentityErasure::AVATAR_RESOURCE_TYPE, $organizationId),
        ]];

        foreach ($this->personReferenceSources as $personReferenceSource) {
            if ($personReferenceSource instanceof OrganizationPersonReferenceSource) {
                $named[$personReferenceSource->axis()->key()] = $personReferenceSource
                    ->retainedPersonIdsIn($organizationId)
                ;
            }
        }

        return $named;
    }
}
