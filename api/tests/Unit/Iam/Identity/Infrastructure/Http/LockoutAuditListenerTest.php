<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Infrastructure\Http;

use Erpify\Iam\Identity\Application\RecordLockoutAuditBestEffort;
use Erpify\Iam\Identity\Infrastructure\Http\LockoutAuditListener;
use Erpify\Tests\Unit\Iam\Identity\Application\IdentityAudits;
use Erpify\Tests\Unit\Iam\Identity\Application\InMemoryIdentityRowLock;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionMethod;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(LockoutAuditListener::class)]
final class LockoutAuditListenerTest extends TestCase
{
    private const string PATH = '/api/v1/backoffice/login';

    #[Test]
    public function aTrippedLockIsWrittenAsARowOfTheRequestThatTrippedIt(): void
    {
        $requestStack = new RequestStack();

        $this->assertSame([self::PATH], $this->pathsSeenByTheWrite($requestStack, UserMother::DEFAULT_ID));
        $this->assertNotInstanceOf(Request::class, $requestStack->getCurrentRequest());
    }

    #[Test]
    public function aFailureThatLockedNobodyWritesNothing(): void
    {
        $this->assertSame([], $this->pathsSeenByTheWrite(new RequestStack(), null));
    }

    /** One event earlier and the row is back in the time the response takes. */
    #[Test]
    public function itListensOnTerminate(): void
    {
        $attributes = (new ReflectionMethod(LockoutAuditListener::class, 'onTerminate'))
            ->getAttributes(AsEventListener::class)
        ;

        $this->assertCount(1, $attributes);
        $this->assertSame(KernelEvents::TERMINATE, $attributes[0]->newInstance()->event);
    }

    /**
     * @return list<string|null>
     */
    private function pathsSeenByTheWrite(RequestStack $requestStack, ?string $lockedIdentity): array
    {
        $auditLogger = new RequestObservingAuditLogger($requestStack);
        $request = Request::create(self::PATH, Request::METHOD_POST);
        $request->attributes->set(LockoutAuditListener::LOCKED_IDENTITY_ATTRIBUTE, $lockedIdentity);

        (new LockoutAuditListener(
            new RecordLockoutAuditBestEffort(
                new InMemoryIdentityRowLock(),
                IdentityAudits::to($auditLogger),
                new NullLogger(),
            ),
            $requestStack,
        ))->onTerminate(new TerminateEvent(
            $this->createStub(HttpKernelInterface::class),
            $request,
            new Response(status: Response::HTTP_UNAUTHORIZED),
        ));

        return $auditLogger->requestPathsAtWrite;
    }
}
