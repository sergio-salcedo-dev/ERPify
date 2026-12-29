<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Invitation\Application\PurgeUserInvitations;
use Erpify\Iam\Session\Application\PurgeUserSessions;
use Erpify\Shared\Audit\Application\AuditSubjectTrailErasure;
use Erpify\Shared\Audit\Domain\AuditResource;
use Erpify\Shared\Event\Application\EventStoreSubjectAnonymiser;
use Erpify\Shared\Event\Application\SubjectPseudonym;
use Erpify\Shared\Event\Application\SubjectPseudonymisation;
use Erpify\Shared\Privacy\Application\PersonReferenceErasure;

/**
 * The passes that take a person's id out of the rows that name them, without the identity: its invitations, both axes
 * of the audit trail, its sessions, the business log and whatever other modules hold.
 *
 * It serves two acts that are not the erasure of an account. A re-sweep repeats them for somebody whose account is
 * already gone, and an organization that somebody leaves runs them over its own rows, for a person who goes on
 * existing. The erasure itself ({@see FulfilIdentityErasure}) keeps its own chain: it deletes the identity in the
 * middle of it and writes there the entry that names the subject.
 *
 * Call it inside the act's transaction. The order is the erasure's: invitations, audit rows, sessions, business log,
 * the rest. **The caller answers for the id being a person's**, because the business log is matched by value
 * ({@see EventStoreSubjectAnonymiser}).
 */
final readonly class EraseSubjectReferences
{
    public function __construct(
        private AuditSubjectTrailErasure $auditTrail,
        private EventStoreSubjectAnonymiser $eventStoreSubjectAnonymiser,
        private PurgeUserSessions $purgeUserSessions,
        private PurgeUserInvitations $purgeUserInvitations,
        private PersonReferenceErasure $personReferenceErasure,
    ) {
    }

    /**
     * @param string|null $organizationId the one organization whose rows are reached, or `null` for every
     *                                    organization's and those of none
     */
    public function erase(string $subjectId, ?string $organizationId = null): ErasedSubjectReferences
    {
        $invitations = $this->purgeUserInvitations->purge($subjectId, $organizationId);

        $subject = AuditResource::of(FulfilIdentityErasure::SUBJECT_RESOURCE_TYPE, $subjectId);
        $anonymisation = null === $organizationId
            ? $this->auditTrail->beginForSubject($subject)
            : $this->auditTrail->beginInOneOrganization($subject, $organizationId);
        $resourceRows = $this->auditTrail->completeForSubject($subject, $anonymisation, $organizationId)
            + $this->auditTrail->completeForSubject(
                AuditResource::of(FulfilIdentityErasure::AVATAR_RESOURCE_TYPE, $subjectId),
                $anonymisation,
                $organizationId,
            );

        $sessions = $this->purgeUserSessions->purge($subjectId, $organizationId);
        $eventRows = $this->eventStoreSubjectAnonymiser->anonymise(SubjectPseudonymisation::of(
            subjectId: $subjectId,
            pseudonym: SubjectPseudonym::fromString($anonymisation->pseudonym),
        ), $organizationId);

        return new ErasedSubjectReferences(
            pseudonym: $anonymisation->pseudonym,
            auditRows: $anonymisation->affectedRows,
            resourceRows: $resourceRows,
            eventRows: $eventRows,
            sessions: $sessions,
            invitations: $invitations,
            contextReferences: $this->personReferenceErasure
                ->eraseReferencesTo($subjectId, $organizationId)
                ->total(),
        );
    }
}
