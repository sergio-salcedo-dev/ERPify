<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Session\Infrastructure\Security;

use Erpify\Iam\Session\Infrastructure\Security\SessionCookieLeavesOnPurpose;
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
#[CoversClass(SessionCookieLeavesOnPurpose::class)]
final class SessionCookieLeavesOnPurposeTest extends TestCase
{
    /**
     * @param list<string> $left
     */
    #[DataProvider('provideTheSessionCookieLeavesOnlyOnPurposeCases')]
    #[Test]
    public function theSessionCookieLeavesOnlyOnPurpose(
        int $status,
        bool $cameWithOne,
        bool $onPurpose,
        int $type,
        array $left,
    ): void {
        $request = Request::create('/api/v1/me', cookies: $cameWithOne ? ['SESSION' => 'of the browser'] : []);
        $request->setSession(new Session(new MockArraySessionStorage('SESSION')));

        if ($onPurpose) {
            SessionCookieLeavesOnPurpose::declare($request);
        }

        $this->assertSame($left, $this->cookiesAnswered($request, $status, $type));
    }

    /**
     * @return iterable<string, array{int, bool, bool, int, list<string>}>
     */
    public static function provideTheSessionCookieLeavesOnlyOnPurposeCases(): iterable
    {
        $both = ['SESSION', 'mercureAuthorization'];
        $other = ['mercureAuthorization'];
        $main = HttpKernelInterface::MAIN_REQUEST;

        yield 'refused late' => [401, true, false, $main, $other];
        yield 'served late, as an upload in course is' => [201, true, false, $main, $other];
        yield 'a public route, late' => [200, true, false, $main, $other];
        yield 'failed late' => [500, true, false, $main, $other];
        yield 'signing out' => [204, true, true, $main, $both];
        yield 'a sign-in withheld' => [401, true, true, $main, $both];
        yield 'a browser that had none' => [200, false, false, $main, $both];
        yield 'inside another request' => [200, true, false, HttpKernelInterface::SUB_REQUEST, $both];
    }

    #[Test]
    public function aRequestWithNoSessionIsLeftAlone(): void
    {
        $this->assertCount(2, $this->cookiesAnswered(
            Request::create('/api/v1/me', cookies: ['SESSION' => 'of the browser']),
            200,
            HttpKernelInterface::MAIN_REQUEST,
        ));
    }

    /**
     * @return list<string>
     */
    private function cookiesAnswered(Request $request, int $status, int $type): array
    {
        $response = new Response(status: $status);
        $response->headers->setCookie(Cookie::create('SESSION', 'another'));
        $response->headers->setCookie(Cookie::create('mercureAuthorization', null, 1, '/.well-known/mercure'));

        (new SessionCookieLeavesOnPurpose())->onResponse(
            new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, $type, $response),
        );

        $names = \array_map(static fn (Cookie $cookie): string => $cookie->getName(), $response->headers->getCookies());
        \sort($names);

        return $names;
    }
}
