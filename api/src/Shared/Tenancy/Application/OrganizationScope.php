<?php

declare(strict_types=1);

namespace Erpify\Shared\Tenancy\Application;

/**
 * Runs a block of work for an organization other than the one the unit of work acts for, or for one when it acts
 * for none: an invitation accepted while another organization's session is live, a sweep that goes through several.
 *
 * Inside it {@see TenantContext} answers that organization, and so does everything that reads it: the database's
 * policies, the log's field, the stamp of a published message. The organization in context before it comes back when
 * the work ends, however it ends.
 *
 * **The id comes from a row this application has already read and trusts, never from a client.** Whoever calls this
 * chooses whose data the work reads and writes, so the callers are listed in `TenantContextOwnershipGateTest`.
 */
interface OrganizationScope
{
    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function within(string $organizationId, callable $work): mixed;
}
