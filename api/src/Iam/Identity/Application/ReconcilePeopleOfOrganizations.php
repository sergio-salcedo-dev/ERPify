<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\Repository\ErasureResweepRepository;
use Erpify\Iam\Identity\Domain\Repository\LiveIdentityDirectory;
use Erpify\Shared\Audit\Application\PeopleNamedByOrganization;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Privacy\Application\OrganizationPersonReferenceSource;
use Erpify\Shared\Privacy\Application\PersonReferenceSource;
use Throwable;

/**
 * The organization axis of {@see ReconcileErasedSubjectReferences}. That one finds the ids no identity backs; this one
 * finds the ids of people who exist, in the rows of an organization that does not have them. Somebody removed from one
 * organization keeps their account while another has them, so nothing the other control asks would notice that the
 * removal left a row behind.
 *
 * It reads the sources that can answer for one organization ({@see OrganizationPersonReferenceSource}) and both axes of
 * the audit trail. The membership is not one of them, since it is what says whom an organization has. The schedule of
 * the re-sweeps names on purpose somebody who left, so there only the overdue ones are told. The event log is not read:
 * an id in it says nothing of being a person's.
 *
 * The reads are not one snapshot: somebody removed between two of them may be reported once and not on the next run.
 */
final readonly class ReconcilePeopleOfOrganizations
{
    /** As {@see ReconcileErasedSubjectReferences} names it. */
    private const string AUDIT_RESOURCE_AXIS = 'audit_log.resource_id';

    private const string AUDIT_ACTOR_AXIS = 'audit_log.actor_id';

    /**
     * @param iterable<PersonReferenceSource> $personReferenceSources
     */
    public function __construct(
        private PeopleOfEveryOrganization $people,
        private PeopleNamedByOrganization $trail,
        private iterable $personReferenceSources,
        private LiveIdentityDirectory $identities,
        private ErasureResweepRepository $erasureResweeps,
        private Clock $clock,
    ) {
    }

    /**
     * @throws PersonReferenceProbeFailed when a read fails, so no verdict is reached
     */
    public function strays(): StrayPersonReferences
    {
        try {
            $strays = [];
            $nobodys = $this->people->idsThatNeverHadACredential();
            $trail = [
                self::AUDIT_RESOURCE_AXIS => $this->trail->asResource(
                    [FulfilIdentityErasure::SUBJECT_RESOURCE_TYPE, FulfilIdentityErasure::AVATAR_RESOURCE_TYPE],
                ),
                self::AUDIT_ACTOR_AXIS => $this->trail->asActor(),
            ];

            foreach ($this->people->organizationIds() as $organizationId) {
                $strays[$organizationId] = $this->straysOf($organizationId, $nobodys, \array_map(
                    static fn (array $byOrganization): array => $byOrganization[$organizationId] ?? [],
                    $trail,
                ));
            }

            return new StrayPersonReferences(\array_filter($strays), $this->overdueResweeps());
        } catch (Throwable $throwable) {
            throw PersonReferenceProbeFailed::reading('the people of each organization', $throwable);
        }
    }

    /**
     * By their age and whatever became of the person since: a re-sweep that keeps failing leaves the rows it was for,
     * and the other control sees only those of people who are gone.
     *
     * @return array<string, non-empty-list<string>>
     */
    private function overdueResweeps(): array
    {
        $now = $this->clock->now();
        $overdue = [];

        foreach ($this->erasureResweeps->findAll() as $erasureResweep) {
            $organizationId = $erasureResweep->organizationId();

            if (null !== $organizationId && $erasureResweep->overdueAt($now)) {
                $overdue[$organizationId][] = $erasureResweep->subjectId();
            }
        }

        return $overdue;
    }

    /**
     * @param list<string>                          $nobodys whom no organization can have
     * @param non-empty-array<string, list<string>> $trail   whom the trail of the organization names, by axis
     *
     * @return array<string, non-empty-list<string>>
     */
    private function straysOf(string $organizationId, array $nobodys, array $trail): array
    {
        $named = [...$trail, ...$this->namedBySources($organizationId)];

        // Whom it has is read after whom it names: somebody who joins in between is then found among its people.
        $its = $this->people->idsOf($organizationId);
        $others = \array_values(\array_unique(\array_diff(\array_merge(...\array_values($named)), $its, $nobodys)));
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
     * @return array<string, list<string>>
     */
    private function namedBySources(string $organizationId): array
    {
        $named = [];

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
