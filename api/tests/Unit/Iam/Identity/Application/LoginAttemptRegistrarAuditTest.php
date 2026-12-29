<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Erpify\Iam\Identity\Application\LoginAttemptRegistrar;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Which identity the registrar tells its caller to write an audit row about: the one this attempt locked, and no other.
 *
 * @internal
 */
#[CoversClass(LoginAttemptRegistrar::class)]
final class LoginAttemptRegistrarAuditTest extends TestCase
{
    use BuildsLockoutRegistrar;

    public function testTheAttemptThatTripsTheLockAnswersTheIdentityItLockedOnce(): void
    {
        $registrar = $this->registrarWith(
            new InMemoryUserRepository($this->userOneAttemptFromLockout()),
            new RecordingEventBus(),
            new InlineTransactionManager(),
        );

        $this->assertSame(UserMother::DEFAULT_ID, $registrar->recordFailure(UserMother::DEFAULT_EMAIL));
        $this->assertNull($registrar->recordFailure(UserMother::DEFAULT_EMAIL), 'it was locked already');
    }

    public function testAnAttemptThatLocksNobodyAnswersNobody(): void
    {
        $registrar = $this->registrarWith(
            new InMemoryUserRepository(UserMother::create()),
            new RecordingEventBus(),
            new InlineTransactionManager(),
        );

        $this->assertNull($registrar->recordFailure(UserMother::DEFAULT_EMAIL), 'below the threshold');
        $this->assertNull($registrar->recordFailure('nobody@erpify.test'), 'an unknown address');
        $this->assertNull($registrar->recordFailure('   '), 'no address at all');
    }
}
