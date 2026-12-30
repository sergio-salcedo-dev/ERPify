<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\Exception\AccountNotManageable;
use Erpify\Iam\Identity\Domain\Exception\AdministrationNoLongerHeld;
use Erpify\Iam\Identity\Domain\Exception\UserNotFound;
use Erpify\Organization\Membership\Application\OrganizationMembers;
use Erpify\Shared\Audit\Application\ActorContextFactory;
use Erpify\Shared\Audit\Domain\ActorType;

/**
 * Whether an organization may act on the whole account of one of its people: unlock it, reset its second factor
 * or erase it. An account belongs to its person, so an organization may only while the person is nowhere else;
 * otherwise one organization would decide what somebody may do in another.
 *
 * What an organization decides about its own membership, roles and suspension, is never asked here.
 *
 * The operator's commands are outside it: they act for the installation or for the person, as the `system` actor. That
 * is read from the trusted actor and not from a parameter, so no caller can ask to be let through and one that forgets
 * to say who it is gets the rule.
 */
final readonly class AccountActPolicy
{
    public function __construct(
        private OrganizationPeople $people,
        private OrganizationMembers $members,
        private ActorContextFactory $actorContext,
        private AdministrationLock $administrationLock,
    ) {
    }

    /**
     * Whether whoever acts still administers the organization, which the route asked when the request arrived. It holds
     * the organization, so the answer lasts until the commit: call it after the address, when the act holds one, and
     * before every other row ({@see AdministrationLock}).
     *
     * @throws AdministrationNoLongerHeld when the acting person no longer administers the organization
     */
    public function ensureStillAdministering(): void
    {
        if (!$this->isTheOperator()) {
            $this->administrationLock->take();
        }
    }

    /**
     * Whether the person is still one of the organization's. The route asked when the request arrived, and they may
     * have left while it waited for their row. Ask it holding that row, as {@see ensureSoleOrganization()}.
     *
     * @throws UserNotFound when the person is not one of this organization's people
     */
    public function ensureIncluded(string $userId): void
    {
        if (!$this->isTheOperator()) {
            $this->people->ensureIncludes($userId);
        }
    }

    /**
     * Ask it while holding the person's identity row: whoever grants or ends a membership holds it too, so the answer
     * is still true when the act commits. Ask it before anything that says more about the person, since a refusal for
     * what they are elsewhere would tell it.
     *
     * @throws UserNotFound         when the person is not one of this organization's people
     * @throws AccountNotManageable when the person is a member of another organization, suspended there or not
     */
    public function ensureSoleOrganization(string $userId): void
    {
        if ($this->isTheOperator()) {
            return;
        }

        $this->people->ensureIncludes($userId);
        $this->ensureOfNoOtherOrganization($userId);
    }

    /**
     * The half of {@see ensureSoleOrganization()} for an act that has already asked for the other, and has since taken
     * away what may be the only reason the person was the organization's: a withdrawn invitation.
     *
     * @throws AccountNotManageable when the person is a member of another organization, suspended there or not
     */
    public function ensureOfNoOtherOrganization(string $userId): void
    {
        if (!$this->isTheOperator() && $this->members->belongsElsewhere($userId)) {
            throw new AccountNotManageable();
        }
    }

    /**
     * Whether whoever asks acts for the person or the installation, and so in every organization.
     */
    public function isTheOperator(): bool
    {
        return ActorType::SYSTEM === $this->actorContext->current()->type;
    }
}
