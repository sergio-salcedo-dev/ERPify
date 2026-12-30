<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Erpify\Iam\Identity\Application\AccountActPolicy;
use Erpify\Iam\Identity\Application\AdministrationLock;
use Erpify\Iam\Identity\Domain\Exception\AccountNotManageable;
use Erpify\Iam\Identity\Domain\Exception\AdministrationNoLongerHeld;
use Erpify\Organization\Membership\Application\OrganizationMembers;
use Erpify\Shared\Audit\Domain\ActorContext;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Unit\Organization\Membership\Application\InMemoryMembershipRepository;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\FixedActorContextFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Whether an administrator may act on the account itself, which every organization of the person shares.
 *
 * @internal
 */
#[CoversClass(AccountActPolicy::class)]
#[CoversClass(AccountNotManageable::class)]
final class AccountActPolicyTest extends TestCase
{
    private const string PERSON = '0190f500-0000-7000-8000-0000000000c1';

    #[Test]
    public function anAdministratorActsOnTheAccountOfAPersonOfNoOtherOrganization(): void
    {
        $this->expectNotToPerformAssertions();

        AccountActs::onAPersonOfNoOtherOrganization()->ensureSoleOrganization(self::PERSON);
    }

    /**
     * The refusal says that much and nothing of which organization, how many, or what the person is there.
     */
    #[Test]
    public function anAdministratorIsRefusedOnAPersonOfAnotherOrganizationAndIsToldNothingMore(): void
    {
        try {
            AccountActs::onAPersonOfAnotherOrganizationToo(self::PERSON)->ensureSoleOrganization(self::PERSON);
            $this->fail('An account another organization shares was acted on.');
        } catch (AccountNotManageable $accountNotManageable) {
            $this->assertSame('account-not-manageable', $accountNotManageable->type());
            $this->assertSame([], $accountNotManageable->context());
        }
    }

    /** Their withdrawn invitation, which made them the organization's, is gone by the time it is asked. */
    #[Test]
    public function aPersonOfNoOrganizationIsNobodyElsesEither(): void
    {
        $this->expectNotToPerformAssertions();

        AccountActs::onAPersonWhoLeft()->ensureOfNoOtherOrganization(self::PERSON);
    }

    #[Test]
    public function aPersonWhoJoinedAnotherOrganizationMeanwhileIsRefused(): void
    {
        $this->expectException(AccountNotManageable::class);

        AccountActs::onAPersonOfAnotherOrganizationToo(self::PERSON)->ensureOfNoOtherOrganization(self::PERSON);
    }

    #[Test]
    public function theInstallationsOperatorActsForEveryOrganization(): void
    {
        $this->expectNotToPerformAssertions();

        $memberships = new InMemoryMembershipRepository();
        $memberships->join(self::PERSON, FixedTenantContext::OTHER_ORGANIZATION_ID);

        $console = new FixedActorContextFactory(ActorContext::system());

        (new AccountActPolicy(
            new ListedOrganizationPeople(),
            new OrganizationMembers($memberships, new FixedTenantContext()),
            $console,
            new AdministrationLock(new InMemoryActiveAdministratorDirectory([]), $console),
        ))->ensureSoleOrganization(self::PERSON);
    }

    #[Test]
    public function whoeverStoppedAdministeringIsToldSo(): void
    {
        $this->expectException(AdministrationNoLongerHeld::class);

        AccountActs::byWhoeverStoppedAdministering()->ensureStillAdministering();
    }

    /** It names no organization, so there is none to hold and nobody to ask about. */
    #[Test]
    public function theOperatorHoldsNoOrganization(): void
    {
        $administrators = new InMemoryActiveAdministratorDirectory([]);
        $console = new FixedActorContextFactory(ActorContext::system());

        (new AccountActPolicy(
            new ListedOrganizationPeople(),
            new OrganizationMembers(new InMemoryMembershipRepository(), new FixedTenantContext()),
            $console,
            new AdministrationLock($administrators, $console),
        ))->ensureStillAdministering();

        $this->assertSame(0, $administrators->setLocksTaken);
    }
}
