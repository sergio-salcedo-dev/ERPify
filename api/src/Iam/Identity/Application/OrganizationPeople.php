<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\Email;
use Erpify\Iam\Identity\Domain\Exception\UserNotFound;
use Erpify\Iam\Identity\Domain\Projection\UserRow;
use Erpify\Shared\Tenancy\Application\TenantNotInContext;
use Erpify\Shared\Uuid\Domain\InvalidUuidException;
use SensitiveParameter;

/**
 * Which people the organization in context may see and act on. An identity belongs to nobody but its person, so every
 * route of the user register that names one asks here and nowhere else: whom it shows and whom it changes are the set
 * the list pages over.
 *
 * Somebody is in it by being a member, or by having an invitation of this organization pending. A pending row says what
 * the organization wrote in the invitation and nothing else, and its id is the invitation's own: whether the address
 * belongs to an account is not something the register can say. Anybody else is absent, exactly as an id that never
 * existed.
 */
interface OrganizationPeople
{
    /**
     * @throws InvalidUuidException when the id is not a well-formed UUID
     * @throws UserNotFound         when the person is not this organization's, whether or not they exist
     * @throws TenantNotInContext   when the unit of work acts for no organization
     */
    public function ensureIncludes(string $userId): void;

    /**
     * What this organization's register says of the person, as committed now.
     *
     * @throws InvalidUuidException when the id is not a well-formed UUID
     * @throws UserNotFound         when the person is not this organization's, whether or not they exist
     * @throws TenantNotInContext   when the unit of work acts for no organization
     */
    public function get(string $userId): UserRow;

    /**
     * Whether a member has the address or an invitation to it is pending, which is all an organization may know of it.
     *
     * @throws TenantNotInContext when the unit of work acts for no organization
     */
    public function includesAddress(#[SensitiveParameter] Email $address): bool;
}
