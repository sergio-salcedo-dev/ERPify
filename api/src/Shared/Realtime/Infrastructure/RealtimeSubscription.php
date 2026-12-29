<?php

declare(strict_types=1);

namespace Erpify\Shared\Realtime\Infrastructure;

use Erpify\Shared\Tenancy\Application\TenantContext;
use Erpify\Shared\Tenancy\Application\TenantNotInContext;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mercure\Authorization;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Throwable;

/**
 * The cookie a browser shows the hub to receive private messages.
 *
 * A browser holds one, whatever it has open, and a stream shows it again each time it reconnects. So it names the
 * topics of every feed the caller may read and not only of the one asked for: a second page would otherwise take the
 * first one's topics away, and that stream would go silent with no error.
 *
 * The hub accepts it without asking this application, until it expires. {@see end()} is for whenever the browser stops
 * acting for whoever it was issued to.
 */
final readonly class RealtimeSubscription
{
    /**
     * @param iterable<RealtimeFeed> $feeds
     */
    public function __construct(
        private Authorization $authorization,
        private AuthorizationCheckerInterface $authorizationChecker,
        private TenantContext $tenant,
        #[AutowireIterator(RealtimeFeed::class)]
        private iterable $feeds,
        #[Autowire(service: 'monolog.logger.observability')]
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Puts the cookie on the response to this request, for the organization it acts for.
     *
     * @throws TenantNotInContext
     */
    public function authorize(Request $request): void
    {
        $organizationId = $this->tenant->organizationId();
        $topics = [];

        foreach ($this->feeds as $feed) {
            if (!$this->authorizationChecker->isGranted($feed->permission())) {
                continue;
            }

            foreach ($feed->topics() as $topic) {
                $topics[] = $topic->inOrganization($organizationId);
            }
        }

        $this->authorization->setCookie($request, $topics);
    }

    /**
     * Takes the cookie away with the response to this request. It never fails what it is part of, a sign-in or a
     * sign-out: a cookie it could not clear expires on its own.
     */
    public function end(Request $request): void
    {
        try {
            $this->authorization->clearCookie($request);
        } catch (Throwable $throwable) {
            $this->logger->warning('The realtime subscriber cookie could not be cleared; it expires on its own.', [
                'exception' => $throwable,
            ]);
        }
    }
}
