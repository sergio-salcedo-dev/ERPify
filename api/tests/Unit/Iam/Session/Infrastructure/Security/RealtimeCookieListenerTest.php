<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Session\Infrastructure\Security;

use Erpify\Iam\Session\Domain\Exception\SessionEvictedBeforeRevocation;
use Erpify\Iam\Session\Infrastructure\Security\RealtimeCookieListener;
use Erpify\Tests\Double\Realtime\RealtimeSubscriptionBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * The endings a browser cannot be driven to at will; the rest are asked of the application by
 * {@see \Erpify\Tests\Functional\Iam\Session\RealtimeCookieEndsWithTheSessionFunctionalTest}.
 *
 * @internal
 */
#[CoversClass(RealtimeCookieListener::class)]
final class RealtimeCookieListenerTest extends TestCase
{
    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function losingTheSessionToAnotherRequestTakesItAwayAndAnotherFailureDoesNot(bool $evicted): void
    {
        $request = Request::create('/api/v1/sessions/revoke-others', Request::METHOD_POST);
        $kernel = $this->createStub(HttpKernelInterface::class);
        (new RealtimeCookieListener(RealtimeSubscriptionBuilder::build()))->onEviction(new ExceptionEvent(
            $kernel,
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            $evicted ? SessionEvictedBeforeRevocation::forRequest() : new RuntimeException(),
        ));

        $cookie = RealtimeSubscriptionBuilder::cookieOf($request, $kernel);
        $this->assertSame($evicted, $cookie?->isCleared() ?? false);
    }
}
