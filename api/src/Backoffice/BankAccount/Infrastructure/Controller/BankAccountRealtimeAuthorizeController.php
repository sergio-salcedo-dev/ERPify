<?php

declare(strict_types=1);

namespace Erpify\Backoffice\BankAccount\Infrastructure\Controller;

use Erpify\Backoffice\BankAccount\Application\Resource\BankAccountRealtimeTopicsResource;
use Erpify\Backoffice\BankAccount\Infrastructure\Realtime\BankAccountRealtimeFeed;
use Erpify\Backoffice\BankAccount\Infrastructure\Security\BankAccountPermission;
use Erpify\Shared\Http\Infrastructure\Responder\ResourceResponder;
use Erpify\Shared\Realtime\Infrastructure\RealtimeSubscription;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Authorizes the browser at the realtime hub and tells it the topics of its organization's bank accounts. The PWA
 * calls it before it opens the same-origin EventSource, and again each time that stream drops.
 *
 * The two-segment `/bank-accounts/{id}` placeholder never captures this three-segment path, so the
 * route needs no priority over the detail route.
 */
final readonly class BankAccountRealtimeAuthorizeController
{
    public function __construct(
        private RealtimeSubscription $subscription,
        private BankAccountRealtimeFeed $feed,
        private ResourceResponder $resourceResponder,
    ) {
    }

    #[Route(
        '/bank-accounts/realtime/authorize',
        name: 'backoffice_bank_account_realtime_authorize',
        methods: ['GET'],
    )]
    #[IsGranted(BankAccountPermission::READ)]
    public function __invoke(Request $request): Response
    {
        return $this->resourceResponder->respond(
            new BankAccountRealtimeTopicsResource(...$this->subscription->authorize($request, $this->feed)),
        );
    }
}
