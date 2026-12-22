<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Http\Infrastructure\Upload;

use Erpify\Shared\Http\Infrastructure\Upload\DiscardRawBodySpoolListener;
use Erpify\Shared\Http\Infrastructure\Upload\PhpUploadBodySpool;
use Erpify\Shared\Http\Infrastructure\Upload\RawBodyRoute;
use Erpify\Tests\Double\Stream\InterruptedBody;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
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
        $this->expectNotToPerformAssertions();

        $this->drain(InterruptedBody::cutByTheClient());
    }

    public function testAnyOtherReadFailurePropagates(): void
    {
        $failure = new RuntimeException('not the body');

        $this->expectExceptionObject($failure);

        $this->drain(InterruptedBody::failingWith($failure));
    }

    private function drain(string $input): void
    {
        $request = new Request();
        $request->attributes->set(RawBodyRoute::ATTRIBUTE, true);

        $listener = new DiscardRawBodySpoolListener(
            new PhpUploadBodySpool(new NullLogger(), \sys_get_temp_dir()),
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
