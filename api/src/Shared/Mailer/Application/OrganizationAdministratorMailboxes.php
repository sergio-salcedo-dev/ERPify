<?php

declare(strict_types=1);

namespace Erpify\Shared\Mailer\Application;

/**
 * Outbound port: who hears about what happened in one organization. The context that owns the memberships answers it.
 */
interface OrganizationAdministratorMailboxes
{
    /**
     * The active administrators of that organization and of no other, empty when it has none.
     *
     * @return list<NotificationRecipient>
     */
    public function of(string $organizationId): array;
}
