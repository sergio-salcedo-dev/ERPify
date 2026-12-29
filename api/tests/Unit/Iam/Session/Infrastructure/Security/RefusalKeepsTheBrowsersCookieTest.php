<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Session\Infrastructure\Security;

use Erpify\Iam\Session\Infrastructure\Security\RefusalKeepsTheBrowsersCookie;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * @internal
 */
#[CoversClass(RefusalKeepsTheBrowsersCookie::class)]
final class RefusalKeepsTheBrowsersCookieTest extends TestCase
{
    /**
     * @param list<string> $left
     */
    #[DataProvider('provideOnlyTheSessionCookieOfARefusalIsTakenOutCases')]
    #[Test]
    public function onlyTheSessionCookieOfARefusalIsTakenOut(int $status, int $type, array $left): void
    {
        $request = Request::create('/api/v1/me');
        $request->setSession(new Session(new MockArraySessionStorage('SESSION')));
        $response = new Response(status: $status);
        $response->headers->setCookie(Cookie::create('SESSION', 'another'));
        $response->headers->setCookie(Cookie::create('mercureAuthorization', null, 1, '/.well-known/mercure'));

        (new RefusalKeepsTheBrowsersCookie())(
            new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, $type, $response),
        );

        $names = \array_map(static fn (Cookie $cookie): string => $cookie->getName(), $response->headers->getCookies());
        \sort($names);
        $this->assertSame($left, $names);
    }

    /**
     * @return iterable<string, array{int, int, list<string>}>
     */
    public static function provideOnlyTheSessionCookieOfARefusalIsTakenOutCases(): iterable
    {
        $both = ['SESSION', 'mercureAuthorization'];

        yield 'refused' => [401, HttpKernelInterface::MAIN_REQUEST, ['mercureAuthorization']];
        yield 'answered, as signing out is' => [204, HttpKernelInterface::MAIN_REQUEST, $both];
        yield 'refused for another reason' => [403, HttpKernelInterface::MAIN_REQUEST, $both];
        yield 'inside another request' => [401, HttpKernelInterface::SUB_REQUEST, $both];
    }

    #[Test]
    public function aRequestWithNoSessionIsLeftAlone(): void
    {
        $response = new Response(status: 401);
        $response->headers->setCookie(Cookie::create('SESSION', 'another'));

        (new RefusalKeepsTheBrowsersCookie())(new ResponseEvent(
            $this->createStub(HttpKernelInterface::class),
            Request::create('/api/v1/me'),
            HttpKernelInterface::MAIN_REQUEST,
            $response,
        ));

        $this->assertCount(1, $response->headers->getCookies());
    }
}
