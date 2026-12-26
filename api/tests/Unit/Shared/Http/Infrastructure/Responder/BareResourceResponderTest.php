<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Shared\Http\Infrastructure\Responder;

use Erpify\Shared\Http\Infrastructure\Responder\BareResourceResponder;
use Erpify\Shared\Images\Application\Resource\HeldImageResource;
use Erpify\Tests\Support\ResourceResponderBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * @internal
 */
#[CoversClass(BareResourceResponder::class)]
final class BareResourceResponderTest extends TestCase
{
    #[Test]
    public function itWritesTheResourceAsTheWholeBody(): void
    {
        $response = ResourceResponderBuilder::bare()->respond(new HeldImageResource('an-id'));

        $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame('application/json', $response->headers->get('Content-Type'));
        $this->assertSame('{"imageId":"an-id"}', $response->getContent());
    }
}
