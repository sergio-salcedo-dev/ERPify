<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\Exception\AccountNotManageable;
use Erpify\Organization\Membership\Application\OrganizationMembers;
use Erpify\Shared\Audit\Application\ActorContextFactory;
use Erpify\Shared\Audit\Domain\ActorType;

/**
 * Whether an organization may act on the whole account of one of its people: deactivate it, unlock it, reset its second
 * factor or erase it. An account belongs to its person, so an organization may only while the person is nowhere else;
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
        private OrganizationMembers $members,
        private ActorContextFactory $actorContext,
    ) {
    }

    /**
     * Ask it while holding the person's identity row: whoever grants a membership holds it too, so the answer is still
     * true when the act commits.
     *
     * @throws AccountNotManageable when the person is a member of another organization, suspended there or not
     */
    public function ensureSoleOrganization(string $userId): void
    {
        if (ActorType::SYSTEM === $this->actorContext->current()->type) {
            return;
        }

        if ($this->members->belongsElsewhere($userId)) {
            throw new AccountNotManageable();
        }
    }
}
