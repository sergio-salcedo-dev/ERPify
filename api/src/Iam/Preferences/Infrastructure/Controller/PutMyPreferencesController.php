<?php

declare(strict_types=1);

namespace Erpify\Iam\Preferences\Infrastructure\Controller;

use Erpify\Iam\Preferences\Application\UpdateUserPreferences;
use Erpify\Iam\Preferences\Infrastructure\Http\UpdateMyPreferencesRequest;
use Erpify\Iam\Preferences\Infrastructure\Http\UserPreferencesResourceMapper;
use Erpify\Iam\Preferences\Infrastructure\Security\Caller;
use Erpify\Shared\Http\Infrastructure\Responder\ResourceResponder;
use Erpify\Shared\Http\Infrastructure\StrictRequestPayload;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/me/preferences', name: 'iam_me_update_preferences', methods: ['PUT'])]
final readonly class PutMyPreferencesController
{
    public function __construct(
        private Caller $caller,
        private UpdateUserPreferences $updateUserPreferences,
        private UserPreferencesResourceMapper $mapper,
        private ResourceResponder $resourceResponder,
    ) {
    }

    public function __invoke(
        #[StrictRequestPayload]
        UpdateMyPreferencesRequest $request,
    ): Response {
        return $this->resourceResponder->respond(
            $this->mapper->toResource(
                $this->updateUserPreferences->update(
                    $this->caller->userId(),
                    $request->theme(),
                    $request->language(),
                ),
            ),
        );
    }
}
