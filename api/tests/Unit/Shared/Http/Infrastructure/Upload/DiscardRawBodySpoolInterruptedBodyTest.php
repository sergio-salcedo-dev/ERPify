<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Http\Infrastructure\Upload;

use Erpify\Shared\Http\Infrastructure\Upload\DiscardRawBodySpoolListener;
use Erpify\Shared\Http\Infrastructure\Upload\PhpUploadBodySpool;
use Erpify\Shared\Http\Infrastructure\Upload\RawBodyRoute;
use Erpify\Tests\Double\Http\RecordingTimeLimit;
use Erpify\Tests\Double\Stream\InterruptedBody;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * @internal
 */
#[CoversClass(DiscardRawBodySpoolListener::class)]
final class DiscardRawBodySpoolInterruptedBodyTest extends TestCase
{
    public function testABodyTheClientStoppedSendingDoesNotThrowOutOfTheResponse(): void
    {
        $this->drain(InterruptedBody::cutByTheClient(), $limit = new RecordingTimeLimit(), new NullLogger());

        $armed = $limit->armed();
        $this->assertSame(60, \end($armed), "the thread's next request does not inherit the drain's own limit");
    }

    public function testAnyOtherReadFailureIsLoggedAndDoesNotThrowEither(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with($this->anything(), ['exceptionClass' => RuntimeException::class])
        ;

        $failure = new RuntimeException('not the body');

        $this->drain(InterruptedBody::failingWith($failure), new RecordingTimeLimit(), $logger);
    }

    private function drain(string $input, RecordingTimeLimit $limit, LoggerInterface $logger): void
    {
        $request = new Request();
        $request->attributes->set(RawBodyRoute::ATTRIBUTE, true);

        $listener = new DiscardRawBodySpoolListener(
            new PhpUploadBodySpool($logger, \sys_get_temp_dir()),
            $limit,
            $input,
        );

        $listener->onResponse(new ResponseEvent(
            $this->createStub(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            new Response(),
        ));
    }
}
