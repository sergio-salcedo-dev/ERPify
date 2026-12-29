<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Realtime\Infrastructure;

use Erpify\Shared\Realtime\Infrastructure\RealtimeSubscription;
use Erpify\Tests\Double\Realtime\FixedRealtimeFeed;
use Erpify\Tests\Double\Realtime\RealtimeSubscriptionBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * A caller who lost a permission after the cookie was given.
 *
 * @internal
 */
#[CoversClass(RealtimeSubscription::class)]
final class NarrowedSubscriptionTest extends TestCase
{
    /**
     * The cookie was given for `a.read` alone.
     *
     * @param list<string> $left
     */
    #[Test]
    #[TestWith([['a.read'], false])]
    #[TestWith([['b.read'], true])]
    #[TestWith([[], true])]
    public function losingAPermissionTheCookieWasGivenForEndsIt(array $left, bool $ended): void
    {
        $feed = new FixedRealtimeFeed('a.read', ['all' => 'test:all']);
        $session = new Session(new MockArraySessionStorage());
        $before = Request::create('/authorize');
        $before->setSession($session);

        RealtimeSubscriptionBuilder::build(['a.read'], [$feed])->authorize($before, $feed);

        $next = Request::create('/anything');
        $next->setSession($session);
        RealtimeSubscriptionBuilder::build($left, [$feed])->endIfNarrowed($next);

        $this->assertSame($ended, $this->cookieIfAny($next)?->isCleared() ?? false);
    }

    #[Test]
    public function aBrowserThatWasGivenNoCookieLosesNone(): void
    {
        $feed = new FixedRealtimeFeed('a.read', ['all' => 'test:all']);
        $subscription = RealtimeSubscriptionBuilder::build([], [$feed]);
        $request = Request::create('/anything');
        $subscription->endIfNarrowed($request);
        $request->setSession(new Session(new MockArraySessionStorage()));
        $subscription->endIfNarrowed($request);

        $this->assertNotInstanceOf(Cookie::class, $this->cookieIfAny($request));
    }

    private function cookieIfAny(Request $request): ?Cookie
    {
        return RealtimeSubscriptionBuilder::cookieOf($request, $this->createStub(HttpKernelInterface::class));
    }
}
