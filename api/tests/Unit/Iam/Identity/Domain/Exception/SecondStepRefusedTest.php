<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Domain\Exception;

use Erpify\Iam\Identity\Domain\Exception\SecondStepRefused;
use Erpify\Shared\ErrorContract\Domain\Exception\Unauthenticated;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * A refused code answers exactly what a wrong password answers: the same type and the same title, so the wire does not
 * say which of the two credentials failed.
 *
 * @internal
 */
#[CoversClass(SecondStepRefused::class)]
final class SecondStepRefusedTest extends TestCase
{
    #[Test]
    public function itSpeaksTheSignInsUniformRefusal(): void
    {
        $exception = new SecondStepRefused();

        $this->assertSame('unauthenticated', $exception->type());
        $this->assertSame('Invalid credentials.', $exception->title());
        $this->assertTrue((new ReflectionClass(SecondStepRefused::class))->implementsInterface(Unauthenticated::class));
    }
}
