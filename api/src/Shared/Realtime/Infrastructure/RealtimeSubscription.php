<?php

declare(strict_types=1);

namespace Erpify\Shared\Realtime\Infrastructure;

use Erpify\Shared\Realtime\Domain\RealtimeTopic;
use Erpify\Shared\Tenancy\Application\TenantContext;
use Erpify\Shared\Tenancy\Application\TenantNotInContext;
use LogicException;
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
    private const string ENDED = '_realtime_subscription_ended';

    /** In the browser's session: the permissions its cookie was given for. */
    private const string GIVEN_FOR = '_realtime_subscription_given_for';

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
     *
     * @return array<string, string> the addresses of the feed asked for, under its own names
     */
    public function authorize(Request $request, RealtimeFeed $asked): array
    {
        $organizationId = $this->tenant->organizationId();
        $addresses = [];
        $permissions = [];

        foreach ($this->feeds as $feed) {
            if (!$this->authorizationChecker->isGranted($feed->permission())) {
                continue;
            }

            $permissions[] = $feed->permission();
            $addresses[$feed::class] = \array_map(
                static fn (RealtimeTopic $topic): string => $topic->inOrganization($organizationId),
                $feed->topics(),
            );
        }

        $answer = $addresses[$asked::class] ?? throw new LogicException(\sprintf(
            'The cookie does not name the topics of %s: its route admits a caller who may not read them.',
            $asked::class,
        ));

        $this->authorization->setCookie(
            $request,
            \array_merge(...\array_map(\array_values(...), \array_values($addresses))),
        );

        if ($request->hasSession()) {
            $request->getSession()->set(self::GIVEN_FOR, $permissions);
        }

        return $answer;
    }

    /**
     * Takes the cookie away when it names a feed the caller may not read any more. A page still open then asks for
     * another, which names what is left.
     *
     * Call it once the caller's permissions are known: whoever has none yet would lose a cookie that is theirs.
     */
    public function endIfNarrowed(Request $request): void
    {
        if (!$request->hasSession()) {
            return;
        }

        $givenFor = $request->getSession()->get(self::GIVEN_FOR);

        if (!\is_array($givenFor)) {
            return;
        }

        foreach ($this->feeds as $feed) {
            if (
                \in_array($feed->permission(), $givenFor, true)
                && !$this->authorizationChecker->isGranted($feed->permission())
            ) {
                $this->end($request);
                $request->getSession()->remove(self::GIVEN_FOR);

                return;
            }
        }
    }

    /**
     * Takes the cookie away with the response to this request. It never fails what it is part of, a sign-in or a
     * sign-out: a cookie it could not clear expires on its own. Calling it again for the same request does nothing.
     */
    public function end(Request $request): void
    {
        if ($request->attributes->getBoolean(self::ENDED)) {
            return;
        }

        try {
            $this->authorization->clearCookie($request);
            $request->attributes->set(self::ENDED, true);
        } catch (Throwable $throwable) {
            $this->logger->warning('The realtime subscriber cookie could not be cleared; it expires on its own.', [
                'exception' => $throwable,
            ]);
        }
    }
}
