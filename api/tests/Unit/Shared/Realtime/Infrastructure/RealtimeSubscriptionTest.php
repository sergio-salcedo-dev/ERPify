<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Realtime\Infrastructure;

use Erpify\Shared\Realtime\Domain\RealtimeTopic;
use Erpify\Shared\Realtime\Infrastructure\RealtimeFeed;
use Erpify\Shared\Realtime\Infrastructure\RealtimeSubscription;
use Erpify\Tests\Double\Realtime\FixedRealtimeFeed;
use Erpify\Tests\Double\Realtime\RealtimeSubscriptionBuilder;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Support\MercureClaims;
use LogicException;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * @internal
 */
#[CoversClass(RealtimeSubscription::class)]
final class RealtimeSubscriptionTest extends TestCase
{
    private const string PREFIX = 'urn:erpify:org:' . FixedTenantContext::OTHER_ORGANIZATION_ID;

    #[Test]
    public function theCookieNamesTheTopicsOfEveryFeedTheCallerMayReadInTheirOrganization(): void
    {
        $request = Request::create('/authorize');
        $asked = new FixedRealtimeFeed('a.read', ['all' => 'test:all', 'one' => 'test:one:{id}']);
        $others = new class () implements RealtimeFeed {
            #[Override]
            public function permission(): string
            {
                return 'c.read';
            }

            /**
             * @return RealtimeTopic[]
             */
            #[Override]
            public function topics(): array
            {
                return ['all' => RealtimeTopic::named('test:others')];
            }
        };
        $refused = new class () implements RealtimeFeed {
            #[Override]
            public function permission(): string
            {
                return 'b.read';
            }

            /**
             * @return RealtimeTopic[]
             */
            #[Override]
            public function topics(): array
            {
                return ['all' => RealtimeTopic::named('test:refused')];
            }
        };
        $addresses = RealtimeSubscriptionBuilder::build(
            ['a.read', 'c.read'],
            [$asked, $refused, $others],
            FixedTenantContext::OTHER_ORGANIZATION_ID,
        )->authorize($request, $asked);

        $this->assertSame(
            ['all' => self::PREFIX . ':test:all', 'one' => self::PREFIX . ':test:one:{id}'],
            $addresses,
        );
        $cookie = $this->cookie($request);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertTrue($cookie->isSecure());
        $this->assertSame(Cookie::SAMESITE_STRICT, $cookie->getSameSite());
        $claims = MercureClaims::of((string) $cookie->getValue());
        $this->assertSame(
            [self::PREFIX . ':test:all', self::PREFIX . ':test:one:{id}', self::PREFIX . ':test:others'],
            $claims->subscribe,
        );
        $this->assertSame([], $claims->publish);
    }

    /** @param list<string> $granted */
    #[Test]
    #[TestWith([['a.read'], false])]
    #[TestWith([[], true])]
    public function aFeedTheCookieDoesNotNameIsNotAnswered(array $granted, bool $registered): void
    {
        $asked = new FixedRealtimeFeed('a.read', ['all' => 'test:all']);
        $subscription = RealtimeSubscriptionBuilder::build($granted, $registered ? [$asked] : []);

        $this->expectException(LogicException::class);
        $subscription->authorize(Request::create('/authorize'), $asked);
    }

    #[Test]
    public function endingItExpiresTheCookieAndEndingItTwiceIsTheSame(): void
    {
        $request = Request::create('/sign-out');
        $log = new TestHandler();
        $subscription = RealtimeSubscriptionBuilder::build(logger: new Logger('test', [$log]));
        $subscription->end($request);
        $subscription->end($request);
        $this->assertSame([], $log->getRecords());

        $cookie = $this->cookie($request);
        $this->assertNull($cookie->getValue());
        $this->assertTrue($cookie->isCleared());
        $this->assertSame('/.well-known/mercure', $cookie->getPath());
    }

    /** No cookie domain reaches both the hub's host and a foreign one, so the library throws. */
    #[Test]
    public function aCookieThatCannotBeClearedIsReportedAndFailsNothing(): void
    {
        $request = Request::create('https://foreign.example/sign-out');
        $log = new TestHandler();
        RealtimeSubscriptionBuilder::build(logger: new Logger('test', [$log]))->end($request);

        $this->assertNotInstanceOf(Cookie::class, $this->cookieIfAny($request));
        $this->assertCount(1, $log->getRecords());
        $this->assertTrue($log->hasWarningThatContains('realtime subscriber cookie'));
    }

    private function cookie(Request $request): Cookie
    {
        $cookie = $this->cookieIfAny($request);
        $this->assertInstanceOf(Cookie::class, $cookie);

        return $cookie;
    }

    private function cookieIfAny(Request $request): ?Cookie
    {
        return RealtimeSubscriptionBuilder::cookieOf($request, $this->createStub(HttpKernelInterface::class));
    }
}
