<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Documents\Document\Infrastructure\Http;

use Erpify\Documents\Document\Infrastructure\Http\DiscardUploadSpoolListener;
use Erpify\Documents\Document\Infrastructure\Http\UploadRoutes;
use Erpify\Shared\Http\Infrastructure\Upload\PhpUploadBodySpool;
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
#[CoversClass(DiscardUploadSpoolListener::class)]
final class DiscardUploadSpoolInterruptedBodyTest extends TestCase
{
    public function testABodyTheClientStoppedSendingDoesNotThrowOutOfTheResponse(): void
    {
        $this->drain(InterruptedBody::cutByTheClient(), $budget = new RecordingTimeBudget(), new NullLogger());

        $armed = $budget->armed();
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

        $this->drain(InterruptedBody::failingWith($failure), new RecordingTimeBudget(), $logger);
    }

    private function drain(string $input, RecordingTimeBudget $budget, LoggerInterface $logger): void
    {
        $request = new Request();
        $request->attributes->set('_route', UploadRoutes::CONTENT);

        $listener = new DiscardUploadSpoolListener(
            new PhpUploadBodySpool($logger, \sys_get_temp_dir()),
            $budget,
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
