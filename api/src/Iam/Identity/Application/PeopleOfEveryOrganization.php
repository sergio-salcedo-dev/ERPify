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
     * Its members, suspended ones too. Somebody it has only invited is an address and has no id.
     *
     * @return list<string> distinct person ids
     */
    public function idsOf(string $organizationId): array;

    /**
     * The identities earlier versions made for an invitation nobody accepted. The trail of whoever invited them names
     * them, no organization has them, and they end with an accepted invitation or by the operator's erasure, never by
     * leaving anything.
     *
     * @return list<string>
     */
    public function idsThatNeverHadACredential(): array;
}
