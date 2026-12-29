<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

/**
 * Counts the stored credentials the identity runtime refuses without a word, in the only place they are visible.
 *
 * A credential {@see \Erpify\Iam\Identity\Domain\HashedPassword} refuses becomes the same refusal an unknown email
 * gets, and that is precisely why the state needs its own reader: the preventive half proves the CODE is written, and
 * only this proves the ROWS are clean. The roles have the same split, asked of the context that stores them
 * ({@see \Erpify\Organization\Membership\Application\StoredMembershipRoles}).
 */
interface StoredIdentityIntegrity
{
    /**
     * How many identities hold a credential the value object refuses.
     *
     * A count and NOT the ids, deliberately: what this control owes is whether the state is clean, and an
     * identity's id is a person reference. Listing them would print person ids into an operator's terminal
     * and into the log of anything that comes to run it unattended — a sink this repo classifies everywhere
     * else, opened here for no gain, since the repair needs a query against the table either way.
     *
     * A null `password_hash` is NOT counted: an `INVITED` identity has no credential yet, which is a
     * lifecycle state and not corruption.
     *
     * @throws StoredIdentityProbeFailed when the read fails, so the caller reaches no verdict
     */
    public function identitiesWithAnUnreadableCredential(): int;

    /**
     * How many identities past the credential-less lifecycle states hold no credential at all.
     *
     * The quietest of them, and the reason it is counted: nothing refuses it loudly. `HashedPassword` is
     * never asked, so no exception exists to catch; the firewall's credentials check simply reads a null
     * password as "cannot authenticate" and answers the same uniform 401 a wrong password gets. The owner is
     * locked out of an `ACTIVE` account with no signal telling them or the operator apart from a typo, and
     * every other control in the repository stays green.
     *
     * `INVITED` and `REVOKED` are excluded because for them the null IS the modelled state, not a fault.
     *
     * @throws StoredIdentityProbeFailed when the read fails, so the caller reaches no verdict
     */
    public function admittedIdentitiesWithoutACredential(): int;
}
