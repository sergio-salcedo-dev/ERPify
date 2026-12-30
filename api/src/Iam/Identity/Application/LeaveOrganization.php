<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\Email;
use Erpify\Iam\Identity\Domain\Entity\ErasureResweep;
use Erpify\Iam\Identity\Domain\Exception\UserNotFound;
use Erpify\Iam\Identity\Domain\Repository\ErasureResweepRepository;
use Erpify\Iam\Identity\Domain\Repository\OwedAdministratorAlertRepository;
use Erpify\Iam\Invitation\Application\PurgeUserInvitations;
use Erpify\Organization\Membership\Application\PurgeUserMembership;
use Erpify\Shared\Audit\Application\AuditLogger;
use Erpify\Shared\Audit\Domain\AuditErasureEvidence;
use Erpify\Shared\Audit\Domain\AuditLevel;
use Erpify\Shared\Tenancy\Application\TenantContext;
use Erpify\Shared\Tenancy\Application\TenantNotInContext;
use SensitiveParameter;

/**
 * Takes somebody who belongs to another organization as well out of the one in context: their membership and sessions
 * here, their invitations, what its administrators were owed about them, and their id in every row of it. Their
 * account, how they sign in and what any other organization holds of them are not touched.
 *
 * Every pass names the organization, so a row of another one is out of reach by the statement and not only by the
 * policy.
 *
 * Call it inside the act's transaction, holding the person's address, their identity and their membership: it decides
 * nothing.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") a collaborator for each thing of theirs that ends here
 */
final readonly class LeaveOrganization
{
    public function __construct(
        private EraseSubjectReferences $references,
        private PurgeUserInvitations $purgeUserInvitations,
        private PurgeUserMembership $purgeUserMembership,
        private OwedAdministratorAlertRepository $owedAdministratorAlerts,
        private ErasureResweepRepository $erasureResweeps,
        private AuditLogger $auditLogger,
        private TenantContext $tenant,
    ) {
    }

    /**
     * @throws TenantNotInContext when the unit of work acts for no organization
     * @throws UserNotFound       when the organization neither has the person nor holds a row that names them
     */
    public function leave(string $userId, #[SensitiveParameter] Email $address): void
    {
        $organizationId = $this->tenant->organizationId();

        $memberships = $this->purgeUserMembership->purge($userId, $organizationId);
        $owedAlerts = $this->owedAdministratorAlerts->deleteAllForUser($userId, $organizationId);
        // A re-sweep never takes it: by then an invitation of this organization is one it sent after they left.
        $pending = $this->purgeUserInvitations->purgePendingTo($address->toString());
        $erased = $this->references->erase($userId, $organizationId);

        if (0 === $memberships + $owedAlerts + $pending + $erased->total()) {
            throw UserNotFound::withId($userId);
        }

        // It names nobody: the person exists, and an entry that said who left would be one more row to erase.
        $this->auditLogger->log(AuditErasureEvidence::ACTOR_TRAIL_ERASED, AuditLevel::SECURITY, null, [
            ...$erased->evidence(),
            'invitations_deleted' => $erased->invitations + $pending,
            'memberships_deleted' => $memberships,
            'owed_administrator_alerts_deleted' => $owedAlerts,
        ]);

        $this->erasureResweeps->save(ErasureResweep::scheduleForOneWhoLeft($userId, $organizationId));
    }
}
