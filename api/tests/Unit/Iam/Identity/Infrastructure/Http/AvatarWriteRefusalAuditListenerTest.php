<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Infrastructure\Http;

use Erpify\Iam\Identity\Domain\Exception\AvatarOwnerOnly;
use Erpify\Iam\Identity\Domain\Exception\UserNotFound;
use Erpify\Iam\Identity\Infrastructure\Http\AvatarWriteRefusalAuditListener;
use Erpify\Shared\Audit\Application\AuditLogger;
use Erpify\Shared\Audit\Domain\AuditLevel;
use Erpify\Shared\ErrorContract\Infrastructure\Http\EventListener\ExceptionResponder;
use Erpify\Shared\Http\Infrastructure\ApiRequestMatcher;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Http\RequestBoundarySecurityAuditDoubles;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Throwable;

/**
 * @internal
 */
#[CoversClass(AvatarWriteRefusalAuditListener::class)]
final class AvatarWriteRefusalAuditListenerTest extends TestCase
{
    use RequestBoundarySecurityAuditDoubles;

    private const string TARGET_ID = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5f';

    public function testRecordsARefusedAvatarWriteAsOneResourceLessSecurityEntryThatNeverNamesTheTarget(): void
    {
        $logger = $this->createMock(AuditLogger::class);
        $logger->expects($this->once())->method('log')
            ->with(
                'USER_AVATAR_WRITE_REFUSED',
                AuditLevel::SECURITY,
                // Resource-less: the id in the path is unverified input, and a row naming it on the person axis
                // would be a reference no identity backs.
                null,
                // The route name tells a set from a removal; the path, and so the target, is never copied.
                ['route' => 'backoffice_user_avatar_set'],
            )
        ;

        $refusal = new AvatarOwnerOnly();
        $event = $this->event($refusal);

        $this->listener($logger)->onException($event);

        $this->assertSame($refusal, $event->getThrowable(), 'a recorded refusal is still answered as its 403');
        $this->assertFalse($event->hasResponse());
    }

    public function testIgnoresAnyOtherFailure(): void
    {
        $logger = $this->createMock(AuditLogger::class);
        $logger->expects($this->never())->method('log');

        $this->ignoringListener($logger)->onException($this->event(new RuntimeException('boom')));
        $this->ignoringListener($logger)->onException($this->event(UserNotFound::withId(self::TARGET_ID)));
    }

    public function testIgnoresAnIdenticalRefusalRaisedOutsideTheApiPipeline(): void
    {
        $logger = $this->createMock(AuditLogger::class);
        $logger->expects($this->never())->method('log');

        $this->ignoringListener($logger)->onException($this->event(new AvatarOwnerOnly(), '/_profiler/0a1b'));
    }

    public function testIgnoresSubRequests(): void
    {
        $logger = $this->createMock(AuditLogger::class);
        $logger->expects($this->never())->method('log');

        $this->ignoringListener($logger)->onException(new ExceptionEvent(
            $this->createStub(HttpKernelInterface::class),
            Request::create('/api/v1/backoffice/users/' . self::TARGET_ID . '/avatar', Request::METHOD_PUT),
            HttpKernelInterface::SUB_REQUEST,
            new AvatarOwnerOnly(),
        ));
    }

    public function testRecordsTheRefusalWithoutARouteRatherThanOmittingTheKey(): void
    {
        $logger = $this->createMock(AuditLogger::class);
        $logger->expects($this->once())->method('log')
            ->with('USER_AVATAR_WRITE_REFUSED', AuditLevel::SECURITY, null, ['route' => null])
        ;

        $this->listener($logger)->onException($this->event(new AvatarOwnerOnly(), route: null));
    }

    public function testHandsAFailedWriteToTheEventRatherThanLettingTheRefusalCompleteUnrecorded(): void
    {
        // Thrown from a `kernel.exception` listener the failure would escape HttpKernel with no Problem Details.
        $failure = new RuntimeException('audit store down');
        $logger = $this->createStub(AuditLogger::class);
        $logger->method('log')->willThrowException($failure);
        $event = $this->event(new AvatarOwnerOnly());

        $this->listener($logger)->onException($event);

        $this->assertWriteFailureOf($failure, $event->getThrowable());
        $this->assertFalse($event->hasResponse(), 'the responder, not this listener, answers the 5xx');
    }

    public function testHandsTheLeakedTransactionRefusalToTheEventChainedToTheRefusal(): void
    {
        $logger = $this->createMock(AuditLogger::class);
        $logger->expects($this->never())->method('log');
        $refusal = new AvatarOwnerOnly();
        $event = $this->event($refusal);

        $this->listenerOverALeakedTransaction($logger)->onException($event);

        $this->assertRefusalOf($refusal, $event->getThrowable());
    }

    public function testRunsBeforeTheProblemDetailsResponder(): void
    {
        // ExceptionEvent extends RequestEvent, whose setResponse() stops propagation, so a listener ordered
        // after the responder would never see the throwable at all.
        // @phpstan-ignore method.alreadyNarrowedType (the assertion IS the test — pins the constant ordering)
        $this->assertGreaterThan(ExceptionResponder::PRIORITY, AvatarWriteRefusalAuditListener::PRIORITY);
    }

    private function listener(AuditLogger $logger): AvatarWriteRefusalAuditListener
    {
        return new AvatarWriteRefusalAuditListener($this->boundaryAudit($logger), new ApiRequestMatcher());
    }

    /**
     * A request this listener does not audit must not reach the audit connection at all.
     */
    private function ignoringListener(AuditLogger $logger): AvatarWriteRefusalAuditListener
    {
        return new AvatarWriteRefusalAuditListener($this->untouchedBoundaryAudit($logger), new ApiRequestMatcher());
    }

    private function listenerOverALeakedTransaction(AuditLogger $logger): AvatarWriteRefusalAuditListener
    {
        return new AvatarWriteRefusalAuditListener(
            $this->leakedTransactionBoundaryAudit($logger),
            new ApiRequestMatcher(),
        );
    }

    private function event(
        Throwable $throwable,
        string $path = '/api/v1/backoffice/users/' . self::TARGET_ID . '/avatar',
        ?string $route = 'backoffice_user_avatar_set',
    ): ExceptionEvent {
        $request = Request::create($path, Request::METHOD_PUT);

        if (null !== $route) {
            $request->attributes->set('_route', $route);
        }

        return new ExceptionEvent(
            $this->createStub(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            $throwable,
        );
    }
}
