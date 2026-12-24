<?php

declare(strict_types=1);

namespace Erpify\Iam\Preferences\Infrastructure\Controller;

use Erpify\Iam\Preferences\Application\ReadUserPreferences;
use Erpify\Iam\Preferences\Infrastructure\Http\UserPreferencesResourceMapper;
use Erpify\Iam\Preferences\Infrastructure\Security\Caller;
use Erpify\Shared\Http\Infrastructure\Responder\ResourceResponder;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/me/preferences', name: 'iam_me_preferences', methods: ['GET'])]
final readonly class GetMyPreferencesController
{
    public function __construct(
        private Caller $caller,
        private ReadUserPreferences $readUserPreferences,
        private UserPreferencesResourceMapper $mapper,
        private ResourceResponder $resourceResponder,
    ) {
    }

    public function __invoke(): Response
    {
        return $this->resourceResponder->respond(
            $this->mapper->toResource($this->readUserPreferences->forUser($this->caller->userId())),
        );
    }
}
