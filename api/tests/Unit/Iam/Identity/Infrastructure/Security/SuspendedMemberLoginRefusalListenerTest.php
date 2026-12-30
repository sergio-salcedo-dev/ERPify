<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Infrastructure\Security;

use Doctrine\DBAL\Exception as DbalException;
use Erpify\Iam\Identity\Infrastructure\Security\SecurityUser;
use Erpify\Iam\Identity\Infrastructure\Security\SuspendedAccountException;
use Erpify\Iam\Identity\Infrastructure\Security\SuspendedMemberLoginRefusalListener;
use Erpify\Iam\Identity\Infrastructure\Security\UnverifiedPasswordLogin;
use Erpify\Iam\Session\Domain\Exception\SessionStoreUnavailable;
use Erpify\Organization\Membership\Application\FindMembershipStanding;
use Erpify\Organization\Membership\Domain\Repository\MembershipRepository;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Unit\Iam\Identity\Application\CountingPreIdentityTimingFloor;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use Erpify\Tests\Unit\Organization\Membership\Application\InMemoryMembershipRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;

/**
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") a real passport, with its badges, and both ports
 */
#[CoversClass(SuspendedMemberLoginRefusalListener::class)]
#[CoversClass(UnverifiedPasswordLogin::class)]
final class SuspendedMemberLoginRefusalListenerTest extends TestCase
{
    private InMemoryMembershipRepository $memberships;

    private CountingPreIdentityTimingFloor $floor;

    private BufferingLogger $logger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->memberships = new InMemoryMembershipRepository();
        $this->floor = new CountingPreIdentityTimingFloor();
        $this->logger = new BufferingLogger();
    }

    #[Test]
    public function somebodySuspendedEverywhereIsRefusedAfterOneFloor(): void
    {
        $this->joinSuspended(FixedTenantContext::ORGANIZATION_ID);
        $this->joinSuspended(FixedTenantContext::OTHER_ORGANIZATION_ID);

        $this->expectException(SuspendedAccountException::class);

        try {
            $this->listen($this->withAPassword());
        } finally {
            $this->assertSame(1, $this->floor->invocations);
            $this->assertSame([], $this->logger->cleanLogs());
        }
    }

    #[Test]
    public function oneOrganizationThatLetsThemWorkIsEnough(): void
    {
        $this->joinSuspended(FixedTenantContext::ORGANIZATION_ID);
        $this->memberships->join(UserMother::DEFAULT_ID, FixedTenantContext::OTHER_ORGANIZATION_ID, Role::VIEWER);

        $this->listen($this->withAPassword());

        $this->assertSame(0, $this->floor->invocations);
    }

    #[Test]
    public function aMemberOfNothingIsRefusedAfterOneFloorAndReportedWithoutNamingThem(): void
    {
        $refused = null;

        try {
            $this->listen($this->withAPassword());
        } catch (SuspendedAccountException $refusal) {
            $refused = $refusal;
        }

        $this->assertInstanceOf(SuspendedAccountException::class, $refused);
        $this->assertSame(1, $this->floor->invocations);

        $records = $this->logger->cleanLogs();
        $this->assertCount(1, $records);
        $said = \json_encode($records, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString(UserMother::DEFAULT_EMAIL, $said);
        $this->assertStringNotContainsString(UserMother::DEFAULT_ID, $said);
    }

    #[Test]
    public function aMemberOfNothingWhoProvedTheAccountOtherwiseIsLeftToTheMint(): void
    {
        $this->listen(new SelfValidatingPassport($this->somebody()));

        $this->assertSame(0, $this->floor->invocations);
        $this->assertSame([], $this->logger->cleanLogs());
    }

    #[Test]
    public function aPasswordAlreadyVerifiedAndALoginWithoutOneAreLeftToTheMint(): void
    {
        $this->joinSuspended(FixedTenantContext::ORGANIZATION_ID);
        $verified = new PasswordCredentials('a-guess');
        $verified->markResolved();

        $this->listen(new Passport($this->somebody(), $verified));
        $this->listen(new SelfValidatingPassport($this->somebody()));

        $this->assertSame(0, $this->floor->invocations);
    }

    #[Test]
    public function membershipsThatCannotBeReadAreAnOutageAndNotARefusal(): void
    {
        $unreadable = $this->createStub(MembershipRepository::class);
        $unreadable->method('standingsOf')->willThrowException($this->createStub(DbalException::class));

        $this->expectException(SessionStoreUnavailable::class);

        $this->listen($this->withAPassword(), $unreadable);
    }

    private function joinSuspended(string $organizationId): void
    {
        $this->memberships->join(UserMother::DEFAULT_ID, $organizationId, Role::VIEWER)->suspend();
    }

    private function withAPassword(): Passport
    {
        return new Passport($this->somebody(), new PasswordCredentials('a-guess'));
    }

    private function somebody(): UserBadge
    {
        return new UserBadge(
            UserMother::DEFAULT_EMAIL,
            static fn (): SecurityUser => new SecurityUser(UserMother::create()),
        );
    }

    private function listen(Passport $passport, ?MembershipRepository $memberships = null): void
    {
        $listener = new SuspendedMemberLoginRefusalListener(
            new FindMembershipStanding($memberships ?? $this->memberships),
            $this->floor,
            $this->logger,
        );

        $listener(new CheckPassportEvent($this->createStub(AuthenticatorInterface::class), $passport));
    }
}
