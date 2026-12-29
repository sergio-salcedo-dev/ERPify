<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Audit\Application\AuditLogger;
use Erpify\Shared\Audit\Domain\AuditLevel;
use Erpify\Shared\Audit\Domain\AuditResource;

/**
 * Records the first roles of a person whose account was just made, however it was made, so one query answers "every
 * role this person was ever given".
 *
 * The action is not the one of a role change on purpose: a first set has no previous one to diff, and collapsing the
 * two would report a creation as a modification. The metadata has the shape {@see ChangeUserRoles} records, sorted and
 * duplicate-free, so the two are comparable as they are.
 *
 * It is called after the save, inside the transaction that makes the account, so the row commits with the person it
 * describes or rolls back with them. The row goes to the organization the unit of work acts for. The resource type is
 * reached through the class declared to erase it, so the same anonymisation pass covers it.
 */
final readonly class RecordGrantedRoles
{
    private const string ROLES_GRANTED_ACTION = 'USER_ROLES_GRANTED';

    public function __construct(private AuditLogger $auditLogger)
    {
    }

    public function record(User $user, Role ...$roles): void
    {
        $granted = \array_values(\array_unique(
            \array_map(static fn (Role $role): string => $role->value, $roles),
        ));
        \sort($granted);

        $this->auditLogger->log(
            self::ROLES_GRANTED_ACTION,
            AuditLevel::SECURITY,
            AuditResource::of(FulfilIdentityErasure::SUBJECT_RESOURCE_TYPE, (string) $user->getId()),
            ['previous_roles' => [], 'new_roles' => $granted],
        );
    }
}
