<?php

declare(strict_types=1);

namespace Erpify\Iam\Invitation\Application;

use Erpify\Iam\Invitation\Domain\Entity\Invitation;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Audit\Application\AuditLogger;
use Erpify\Shared\Audit\Domain\AuditLevel;
use Erpify\Shared\Audit\Domain\AuditResource;
use LogicException;

/**
 * What the trail keeps of an invitation before anybody accepts it: who sent it, asking for which roles, and who sent
 * it again or took it back. The event store records the transition and never who caused it.
 *
 * The rows are about the invitation and never about a person, since there may be none and the organization is not told
 * whether there is one. They carry no address either: a row of the trail outlives the invitation, and no erasure would
 * find an address in it.
 *
 * Call it inside the transaction of the act, so the row commits with it.
 */
final readonly class RecordInvitationAudit
{
    /** The audit `resource_type` of an invitation, whose id denotes the invitation itself. */
    public const string RESOURCE_TYPE = 'Invitation';

    private const string CREATED_ACTION = 'INVITATION_CREATED';

    private const string ROLES_REQUESTED_ACTION = 'USER_ROLES_REQUESTED';

    private const string RESENT_ACTION = 'INVITATION_RESENT';

    private const string REVOKED_ACTION = 'INVITATION_REVOKED';

    public function __construct(private AuditLogger $auditLogger)
    {
    }

    /**
     * The roles are a row of their own, shaped as a change of roles is, so that one question over the trail answers
     * every role anybody was ever offered or given.
     */
    public function created(Invitation $invitation): void
    {
        $this->record(self::CREATED_ACTION, $invitation);
        $this->record(self::ROLES_REQUESTED_ACTION, $invitation, [
            'previous_roles' => [],
            'new_roles' => \array_map(static fn (Role $role): string => $role->value, $invitation->roles()),
        ]);
    }

    public function resent(Invitation $invitation): void
    {
        $this->record(self::RESENT_ACTION, $invitation);
    }

    public function revoked(Invitation $invitation): void
    {
        $this->record(self::REVOKED_ACTION, $invitation);
    }

    /**
     * @param array<string, list<string>> $metadata
     */
    private function record(string $action, Invitation $invitation, array $metadata = []): void
    {
        $this->auditLogger->log(
            $action,
            AuditLevel::SECURITY,
            AuditResource::of(
                self::RESOURCE_TYPE,
                $invitation->getId() ?? throw new LogicException('An invitation carries an id from its creation.'),
            ),
            $metadata,
        );
    }
}
