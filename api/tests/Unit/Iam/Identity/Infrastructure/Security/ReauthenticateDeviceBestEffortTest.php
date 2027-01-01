<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Infrastructure\Security;

use Erpify\Iam\Identity\Application\SecondStep;
use Erpify\Iam\Identity\Domain\Entity\TotpFactor;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\Exception\AccountSuspended;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Identity\Infrastructure\Security\ReauthenticateDevice;
use Erpify\Iam\Identity\Infrastructure\Security\ReauthenticateDeviceBestEffort;
use Erpify\Iam\Identity\Infrastructure\Security\ReauthenticationOutcome;
use Erpify\Tests\Unit\Iam\Identity\Application\InMemoryTotpFactorRepository;
use Erpify\Tests\Unit\Iam\Identity\Application\InMemoryUserRepository;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\TotpFactorMother;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * The containment around the post-commit re-login, pinned where its removal is observable.
 *
 * It needs pinning precisely because it is invisible on the happy path: the branch only runs when the wall
 * refuses, and letting the refusal escape would answer a request whose mutation fully committed with a 403 or
 * a 500. No functional test reaches it — under `KernelBrowser` the programmatic login runs but its listeners
 * do not — so this is where "a failed re-login never decides the status code" is actually asserted.
 *
 * The refusal is provoked through the real collaborator rather than a double of it: `ReauthenticateDevice` is
 * `final readonly`, and an identity out of service behind an in-memory repository reproduces exactly the throw the
 * production path would raise.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the re-login, its repositories, the factor, the logger and the
 *                                                   firewall double
 */
#[CoversClass(ReauthenticateDeviceBestEffort::class)]
final class ReauthenticateDeviceBestEffortTest extends TestCase
{
    public function testARefusedReLoginIsSwallowedAndRecordedAsCritical(): void
    {
        $user = UserMother::revoked();

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('critical');

        // Containing the refusal must not soften it: the wall still refuses, so no session is minted.
        $security = $this->createMock(Security::class);
        $security->expects($this->never())->method('login');

        // No exception escapes: the mutation this follows has already committed.
        $outcome = $this->bestEffort($user, $logger, $security)
            ->reauthenticate(UserMother::DEFAULT_EMAIL, $this->notRequired())
        ;

        $this->assertSame(ReauthenticationOutcome::Failed, $outcome);
    }

    public function testAnIdentityThatVanishedIsContainedToo(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('critical');

        $security = $this->createMock(Security::class);
        $security->expects($this->never())->method('login');

        $this->bestEffort(null, $logger, $security)->reauthenticate(UserMother::DEFAULT_EMAIL, $this->notRequired());
    }

    public function testAnAdmittedIdentityMintsAndSaysNothing(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('critical');

        $security = $this->createMock(Security::class);
        $security->expects($this->once())->method('login');

        $outcome = $this->bestEffort(UserMother::create(), $logger, $security)
            ->reauthenticate(UserMother::DEFAULT_EMAIL, $this->notRequired())
        ;

        $this->assertSame(ReauthenticationOutcome::SignedIn, $outcome);
    }

    public function testASuspendedPersonIsToldApartAndNothingIsLogged(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('critical');

        // The refusal is the session mint's, which the programmatic login reaches through its listener.
        $security = $this->createStub(Security::class);
        $security->method('login')->willThrowException(new AccountSuspended());

        $outcome = $this->bestEffort(UserMother::create(), $logger, $security)
            ->reauthenticate(UserMother::DEFAULT_EMAIL, $this->notRequired())
        ;

        $this->assertSame(ReauthenticationOutcome::AccessSuspended, $outcome);
    }

    /**
     * The second-step backstop meets the same containment: a re-login that would admit an identity with an enabled
     * factor behind a "not required" statement is refused, logged at `critical`, and mints nothing.
     */
    public function testARefusedSecondStepStatementIsContainedAndMintsNothing(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('critical');

        $security = $this->createMock(Security::class);
        $security->expects($this->never())->method('login');

        $this->bestEffort(UserMother::create(), $logger, $security, TotpFactorMother::enabledFor())
            ->reauthenticate(UserMother::DEFAULT_EMAIL, $this->notRequired())
        ;
    }

    private function notRequired(): SecondStep
    {
        return SecondStep::notRequired(UserMother::DEFAULT_ID)
            ->behind(HashedPassword::fromHash(UserMother::DEFAULT_HASH))
        ;
    }

    private function bestEffort(
        ?User $user,
        LoggerInterface $logger,
        ?Security $security = null,
        TotpFactor ...$factors,
    ): ReauthenticateDeviceBestEffort {
        $users = new InMemoryUserRepository($user);

        return new ReauthenticateDeviceBestEffort(
            new ReauthenticateDevice(
                $users,
                new InMemoryTotpFactorRepository(...$factors),
                $security ?? $this->createStub(Security::class),
            ),
            $logger,
        );
    }
}
