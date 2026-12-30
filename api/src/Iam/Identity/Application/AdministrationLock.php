<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\Exception\AdministrationNoLongerHeld;
use Erpify\Iam\Identity\Domain\Repository\ActiveAdministratorDirectory;
use Erpify\Shared\Audit\Application\ActorContextFactory;
use Erpify\Shared\Audit\Domain\ActorType;

/**
 * The first step of every act that changes who may do what in an organization, and of every act of one of its
 * administrators on the account of a person of it: it takes the organization's lock and
 * then asks again whether whoever acts is one of its administrators.
 *
 * The permission of the request was decided when it arrived. Between that and the lock another administrator may have
 * taken the role away, and without the second reading somebody demoted could still promote another, or themselves
 * through another, with the authority they just lost. Under the lock nobody can take it away until the act commits.
 *
 * The console has no session and answers to whoever runs it, so `system` is not asked.
 */
final readonly class AdministrationLock
{
    public function __construct(
        private ActiveAdministratorDirectory $administrators,
        private ActorContextFactory $actorContext,
    ) {
    }

    /**
     * Call it inside the act's transaction and before the lock of any other row: the organization's comes first for
     * everybody. An act that also holds an address ({@see IdentityAddressLock}) holds it before this, as everybody who
     * takes both does.
     *
     * @throws AdministrationNoLongerHeld when the acting person no longer administers the organization in context (403)
     */
    public function take(): void
    {
        $this->administrators->lockAdministration();

        $actor = $this->actorContext->current();

        if (ActorType::SYSTEM === $actor->type) {
            return;
        }

        if (
            ActorType::USER !== $actor->type
            || null === $actor->actorId
            || !$this->administrators->includes($actor->actorId)
        ) {
            throw new AdministrationNoLongerHeld();
        }
    }
}
