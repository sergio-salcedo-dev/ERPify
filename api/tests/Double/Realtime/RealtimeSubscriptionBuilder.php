<?php

declare(strict_types=1);

namespace Erpify\Tests\Double\Realtime;

use Erpify\Shared\Realtime\Infrastructure\RealtimeFeed;
use Erpify\Shared\Realtime\Infrastructure\RealtimeSubscription;
use Erpify\Tests\Double\Mercure\LegacyProtocolAuthorization;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Mercure\EventSubscriber\SetCookieSubscriber;

/** The real subscription over the real cookie minting, for a caller holding the permissions given. */
final readonly class RealtimeSubscriptionBuilder
{
    /**
     * @param list<string>       $granted
     * @param list<RealtimeFeed> $feeds
     */
    public static function build(
        array $granted = [],
        array $feeds = [],
        string $organizationId = FixedTenantContext::ORGANIZATION_ID,
        LoggerInterface $logger = new NullLogger(),
    ): RealtimeSubscription {
        return new RealtimeSubscription(
            LegacyProtocolAuthorization::create(),
            new GrantedPermissions($granted),
            new FixedTenantContext($organizationId),
            $feeds,
            $logger,
        );
    }

    /** The realtime cookie a response to the request carries. */
    public static function cookieOf(Request $request, HttpKernelInterface $kernel): ?Cookie
    {
        $response = new Response();
        (new SetCookieSubscriber())->onKernelResponse(
            new ResponseEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST, $response),
        );

        return \array_find(
            $response->headers->getCookies(),
            static fn (Cookie $cookie): bool => 'mercureAuthorization' === $cookie->getName(),
        );
    }
}
