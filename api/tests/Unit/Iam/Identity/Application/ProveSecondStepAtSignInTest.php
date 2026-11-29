<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Erpify\Iam\Identity\Application\ProveSecondStepAtSignIn;
use Erpify\Iam\Identity\Domain\Exception\SecondFactorRequired;
use Erpify\Iam\Identity\Domain\Exception\SecondStepRefused;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\TotpFactorMother;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The pre-session flows' vocabulary over the one verifier: "not required" for an identity without a factor,
 * `second-factor-required` for a missing code, and the uniform refusal for a refused code or an identity gone between
 * its credential and its code.
 *
 * @internal
 */
#[CoversClass(ProveSecondStepAtSignIn::class)]
final class ProveSecondStepAtSignInTest extends TestCase
{
    #[Test]
    public function anIdentityWithoutAFactorIsNotRequiredToTakeTheStep(): void
    {
        $secondStep = SecondStepDoubles::proveSecondStepAtSignIn()->prove(UserMother::DEFAULT_ID, '123456');

        $this->assertFalse($secondStep->codeAccepted);
        $this->assertTrue($secondStep->concerns(UserMother::DEFAULT_ID));
    }

    #[Test]
    public function anEnabledFactorWithoutACodeAnswersSecondFactorRequired(): void
    {
        $prover = SecondStepDoubles::proveSecondStepAtSignIn(
            new InMemoryTotpFactorRepository(TotpFactorMother::enabledFor()),
        );

        $this->expectException(SecondFactorRequired::class);

        $prover->prove(UserMother::DEFAULT_ID, null);
    }

    #[Test]
    public function anIdentityGoneBeforeItsCodeAnswersTheUniformRefusal(): void
    {
        $users = new InMemoryUserRepository(UserMother::create());
        $users->goneUnderLock = true;

        $prover = new ProveSecondStepAtSignIn($users, SecondStepDoubles::verifier(), new InlineTransactionManager());

        $this->expectException(SecondStepRefused::class);

        $prover->prove(UserMother::DEFAULT_ID, null);
    }
}
