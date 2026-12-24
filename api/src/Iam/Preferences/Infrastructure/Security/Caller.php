<?php

declare(strict_types=1);

namespace Erpify\Iam\Preferences\Infrastructure\Security;

use Erpify\Shared\Audit\Application\ActorContextFactory;
use Erpify\Shared\Audit\Domain\ActorType;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * The signed-in person a self-service request is made by. The routes of this module carry no id in their
 * path, so this is the only place a person's id enters it: nobody can name somebody else's preferences.
 */
final readonly class Caller
{
    public function __construct(
        private ActorContextFactory $actorContext,
    ) {
    }

    /**
     * @throws AccessDeniedException when the request is not made by a person (an API key, the system)
     */
    public function userId(): string
    {
        $actor = $this->actorContext->current();

        if (ActorType::USER !== $actor->type || null === $actor->actorId) {
            throw new AccessDeniedException();
        }

        return $actor->actorId;
    }
}
