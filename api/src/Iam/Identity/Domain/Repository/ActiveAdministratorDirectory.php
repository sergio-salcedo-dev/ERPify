<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Domain\Repository;

/**
 * Consumer-owned port over the administrators of the organization in context, answering what the write-side use cases
 * must ask before they change one: does the active-`ADMIN` set survive this person leaving it, and does this person
 * hold the role at all?
 *
 * An active administrator is two facts of two owners: a membership that is `ACTIVE` and holds `ADMIN`, and an identity
 * that is `ACTIVE`. Both answers are a bare `bool`, so neither aggregate crosses the boundary.
 */
interface ActiveAdministratorDirectory
{
    /**
     * Holds "who administers this organization" until the caller's transaction ends. Every act that can take an active
     * administrator away, by role, by suspension or by deactivating the account, takes it before anything else, so two
     * of them never each find the other's administrator still there.
     *
     * It is one row, the organization's, and it is taken before the identity's: whoever holds an identity never waits
     * for it, so the two cannot close a cycle.
     *
     * **Must run inside the caller's transaction.**
     */
    public function lockAdministration(): void;

    /**
     * Whether this person is one of the active administrators of the organization in context.
     *
     * It takes no lock: it is true at commit only for a caller that holds {@see lockAdministration()}.
     */
    public function includes(string $userId): bool;

    /**
     * Whether the active-`ADMIN` set survives this person being taken OUT of it. Somebody the set does not hold is
     * removed from nothing and so survives trivially: the answer is `true` however few administrators there are, the
     * empty set included, and only the set's sole member drains it. Read instead as "is some OTHER active administrator
     * left", an organization with none would refuse every caller, a plain `VIEWER` whose change has no bearing on it
     * included.
     *
     * It takes no lock: it is true at commit only for a caller that holds {@see lockAdministration()}.
     */
    public function survivesRemovalOf(string $userId): bool;

    /**
     * Whether this person holds `ADMIN` in any organization, whatever their status there or the account's. A
     * per-subject precondition rather than a set invariant, and it takes NO lock, so its answer is only true of the
     * instant it was asked. That makes it a fast refusal, never a guarantee: use it to reject early and cheaply, and
     * {@see holdsAdministratorRoleForUpdate()} to decide.
     */
    public function holdsAdministratorRole(string $userId): bool;

    /**
     * The same question asked while the identity's row is held `FOR UPDATE`, so the answer still holds at commit: every
     * writer of a role takes that row first.
     *
     * The unlocked reading cannot carry this precondition: between it and the `DELETE` it guards, a concurrent
     * grant commits and an administrator is erased having never been demoted — with no `USER_ROLES_CHANGED`
     * ahead of it in the trail, which is the whole reason the refusal exists.
     *
     * **Must run inside the caller's transaction**: outside one Postgres releases the lock at statement end and this
     * silently becomes the unlocked reading again.
     *
     * Two boundaries it does not cover. A `FOR UPDATE` matching NO row takes no lock, so somebody absent is locked
     * against nothing — harmless only because every creation path mints a server-side UUID, so no concurrent `INSERT`
     * can claim that id. And on a refusal nothing is deleted, so it is held on a live administrator's row until the
     * rollback.
     */
    public function holdsAdministratorRoleForUpdate(string $userId): bool;
}
