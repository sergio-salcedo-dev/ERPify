<?php

declare(strict_types=1);

namespace Erpify\Backoffice\Bank\Infrastructure\Controller;

use Erpify\Backoffice\Bank\Application\Resource\BankRealtimeTopicsResource;
use Erpify\Backoffice\Bank\Infrastructure\Realtime\BankRealtimeFeed;
use Erpify\Backoffice\Bank\Infrastructure\Security\BankPermission;
use Erpify\Shared\Http\Infrastructure\Responder\ResourceResponder;
use Erpify\Shared\Realtime\Infrastructure\RealtimeSubscription;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Authorizes the browser at the realtime hub and tells it the topics of its organization's banks. The PWA calls it
 * before it opens the same-origin EventSource, and again each time that stream drops.
 */
final readonly class BankRealtimeAuthorizeController
{
    public function __construct(
        private RealtimeSubscription $subscription,
        private BankRealtimeFeed $feed,
        private ResourceResponder $resourceResponder,
    ) {
    }

    #[Route('/banks/realtime/authorize', name: 'backoffice_bank_realtime_authorize', methods: ['GET'])]
    #[IsGranted(BankPermission::READ)]
    public function __invoke(Request $request): Response
    {
        return $this->resourceResponder->respond(
            new BankRealtimeTopicsResource(...$this->subscription->authorize($request, $this->feed)),
        );
    }
}
