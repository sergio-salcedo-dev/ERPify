<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Erpify\Iam\Identity\Application\AccountActPolicy;
use Erpify\Iam\Identity\Domain\Exception\AccountNotManageable;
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

    #[Test]
    public function theInstallationsOperatorActsForEveryOrganization(): void
    {
        $this->expectNotToPerformAssertions();

        $memberships = new InMemoryMembershipRepository();
        $memberships->join(self::PERSON, FixedTenantContext::OTHER_ORGANIZATION_ID);

        (new AccountActPolicy(
            new OrganizationMembers($memberships, new FixedTenantContext()),
            new FixedActorContextFactory(ActorContext::system()),
        ))->ensureSoleOrganization(self::PERSON);
    }
}
