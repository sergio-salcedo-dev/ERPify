<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Domain\Exception;

use Erpify\Iam\Identity\Domain\Exception\SecondFactorRequired;
use Erpify\Shared\ErrorContract\Domain\Exception\Unauthenticated;
use Erpify\Shared\Monitoring\Domain\RoutineOutcome;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * @internal
 */
#[CoversClass(SecondFactorRequired::class)]
final class SecondFactorRequiredTest extends TestCase
{
    #[Test]
    public function itAsksForTheCodeUnderItsOwnType(): void
    {
        $exception = new SecondFactorRequired();

        $this->assertSame('second-factor-required', $exception->type());
        $this->assertSame('A verification code from your authenticator app is required.', $exception->title());
    }

    /**
     * A 401 a client answers by repeating the request with a code, and a routine outcome rather than an incident.
     */
    #[Test]
    public function itIsAnUnauthenticatedRoutineOutcome(): void
    {
        $class = new ReflectionClass(SecondFactorRequired::class);

        $this->assertTrue($class->implementsInterface(Unauthenticated::class));
        $this->assertTrue($class->implementsInterface(RoutineOutcome::class));
    }
}
