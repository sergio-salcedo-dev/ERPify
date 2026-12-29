<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

/**
 * Who each organization of the installation has, for the control that compares it with whom its rows name. It is not
 * for a request: whoever holds it reads across organizations.
 */
interface PeopleOfEveryOrganization
{
    /**
     * @return list<string> the id of every organization, ordered
     */
    public function organizationIds(): array;

    /**
     * Everybody the organization has a reason to name: its members, whoever its register shows, and whoever it invited
     * and has not joined.
     *
     * @return list<string> distinct person ids
     */
    public function idsOf(string $organizationId): array;
}
