<?php

declare(strict_types=1);

namespace Erpify\Shared\Access\Infrastructure;

use Erpify\Shared\Audit\Application\ActorContextFactory;
use Erpify\Shared\Audit\Domain\ActorType;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * The signed-in person a request is made by, for a controller that acts in that person's name. The id comes from
 * the session and never from the request, so no caller can name somebody else.
 */
final readonly class Caller
{
    public function __construct(
        private ActorContextFactory $actorContext,
    ) {
    }

    /**
     * @throws AccessDeniedException when the request is not made by a person (nobody, an API key, the system)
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
