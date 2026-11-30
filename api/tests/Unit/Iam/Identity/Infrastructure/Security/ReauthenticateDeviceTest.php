<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Infrastructure\Security;

use Erpify\Iam\Identity\Application\SecondStep;
use Erpify\Iam\Identity\Domain\Entity\TotpFactor;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\Exception\AccountDeactivated;
use Erpify\Iam\Identity\Domain\Exception\AccountSuspended;
use Erpify\Iam\Identity\Infrastructure\Security\ReauthenticateDevice;
use Erpify\Iam\Identity\Infrastructure\Security\SecondStepLoginGate;
use Erpify\Tests\Unit\Iam\Identity\Application\InMemoryTotpFactorRepository;
use Erpify\Tests\Unit\Iam\Identity\Application\InMemoryUserRepository;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\TotpFactorMother;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Response;

/**
 * The admission wall in front of every programmatic login, pinned where its removal is *observable*.
 *
 * It needs its own test because coverage was not the same thing as falsifiability here: the guard runs on the
 * happy path of the functional suite, so it counted as covered, while deleting it left every gate green — no
 * assertion anywhere depended on it. The three flows that re-authenticate all do so post-commit, so nothing
 * upstream refuses on their behalf; if this collaborator admits a walled identity, a session is minted for it.
 *
 * It is also the second-step backstop: a statement about another identity, or a "not required" statement for an
 * identity whose factor is enabled, is refused before any login is attempted.
 *
 * Doubles rather than a firewall on purpose: `Security::login()` is the one step that would need a real
 * request context, and every case below is about whether the wall lets execution reach it at all.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the re-login, its repositories, the factor and the firewall
 *                                                   double the cases arrange
 */
#[CoversClass(ReauthenticateDevice::class)]
final class ReauthenticateDeviceTest extends TestCase
{
    public function testItMintsForAnIdentityThatIsStillAdmissible(): void
    {
        $security = $this->createMock(Security::class);
        $security->expects($this->once())->method('login');

        $this->device(UserMother::create(), $security)->reauthenticate(UserMother::DEFAULT_EMAIL, $this->notRequired());
    }

    public function testItRefusesToMintForAnIdentitySuspendedWhileTheRequestWasInFlight(): void
    {
        $user = UserMother::create();
        $user->suspend();

        $security = $this->createMock(Security::class);
        $security->expects($this->never())->method('login');

        $this->expectException(AccountSuspended::class);

        $this->device($user, $security)->reauthenticate(UserMother::DEFAULT_EMAIL, $this->notRequired());
    }

    public function testItRefusesToMintForAnIdentityDeactivatedWhileTheRequestWasInFlight(): void
    {
        $user = UserMother::create();
        $user->deactivate();

        $security = $this->createMock(Security::class);
        $security->expects($this->never())->method('login');

        $this->expectException(AccountDeactivated::class);

        $this->device($user, $security)->reauthenticate(UserMother::DEFAULT_EMAIL, $this->notRequired());
    }

    /**
     * An identity that never completed its invitation holds no credential, so a flow arriving here with one
     * is an orchestration fault. The wall refuses it in the same breath as the other two rather than trusting
     * the caller to have checked.
     */
    public function testItRefusesToMintForAnIdentityThatNeverActivated(): void
    {
        $security = $this->createMock(Security::class);
        $security->expects($this->never())->method('login');

        $this->expectException(AccountDeactivated::class);

        $this->device(UserMother::invited(), $security)
            ->reauthenticate(UserMother::DEFAULT_EMAIL, $this->notRequired())
        ;
    }

    /**
     * The row vanishing between a committed credential change and this line is an orchestration fault, not a
     * user path — it must fail closed rather than mint a session for an identity nobody can vouch for.
     */
    public function testItFailsClosedWhenTheIdentityIsGone(): void
    {
        $security = $this->createMock(Security::class);
        $security->expects($this->never())->method('login');

        $this->expectException(LogicException::class);

        $this->device(null, $security)->reauthenticate(UserMother::DEFAULT_EMAIL, $this->notRequired());
    }

    public function testTheLoginCarriesTheSecondStepStatementForTheGate(): void
    {
        $statement = SecondStep::accepted(UserMother::DEFAULT_ID);
        $arguments = [];
        $security = $this->createMock(Security::class);
        $security->expects($this->once())->method('login')->willReturnCallback(
            static function (mixed ...$passed) use (&$arguments): ?Response {
                $arguments = $passed;

                return null;
            },
        );

        $this->device(UserMother::create(), $security, TotpFactorMother::enabledFor())
            ->reauthenticate(UserMother::DEFAULT_EMAIL, $statement)
        ;

        $this->assertContains([SecondStepLoginGate::PROOF_ATTRIBUTE => $statement], $arguments);
    }

    /**
     * The backstop: a caller that never asked for the code — or asked before the factor was enabled — states
     * "not required", and an identity whose factor is enabled is refused before any login is attempted.
     */
    public function testItRefusesANotRequiredStatementForAnIdentityWithAnEnabledFactor(): void
    {
        $security = $this->createMock(Security::class);
        $security->expects($this->never())->method('login');

        $this->expectException(LogicException::class);

        $this->device(UserMother::create(), $security, TotpFactorMother::enabledFor())
            ->reauthenticate(UserMother::DEFAULT_EMAIL, $this->notRequired())
        ;
    }

    public function testItRefusesAStatementAboutAnotherIdentity(): void
    {
        $security = $this->createMock(Security::class);
        $security->expects($this->never())->method('login');

        $this->expectException(LogicException::class);

        $this->device(UserMother::create(), $security)
            ->reauthenticate(UserMother::DEFAULT_EMAIL, SecondStep::accepted('0190f500-0000-7000-8000-0000000000ee'))
        ;
    }

    private function notRequired(): SecondStep
    {
        return SecondStep::notRequired(UserMother::DEFAULT_ID);
    }

    private function device(?User $user, Security $security, TotpFactor ...$factors): ReauthenticateDevice
    {
        $users = new InMemoryUserRepository($user);

        return new ReauthenticateDevice($users, new InMemoryTotpFactorRepository(...$factors), $security);
    }
}
