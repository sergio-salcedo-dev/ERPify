<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Erpify\Iam\Identity\Application\AccountActPolicy;
use Erpify\Organization\Membership\Application\OrganizationMembers;
use Erpify\Shared\Audit\Domain\ActorContext;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Unit\Organization\Membership\Application\InMemoryMembershipRepository;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\FixedActorContextFactory;

/**
 * The real {@see AccountActPolicy} as an administrator meets it, over a person who is in no other organization or in one
 * more.
 *
 * @internal
 */
final readonly class AccountActs
{
    public static function onAPersonOfNoOtherOrganization(): AccountActPolicy
    {
        return self::over(new InMemoryMembershipRepository());
    }

    public static function onAPersonOfAnotherOrganizationToo(string $userId): AccountActPolicy
    {
        $memberships = new InMemoryMembershipRepository();
        $memberships->join($userId, FixedTenantContext::OTHER_ORGANIZATION_ID);

        return self::over($memberships);
    }

    private static function over(InMemoryMembershipRepository $memberships): AccountActPolicy
    {
        return new AccountActPolicy(
            new OrganizationMembers($memberships, new FixedTenantContext()),
            new FixedActorContextFactory(ActorContext::forUser(Uuid::generate())),
        );
    }
}
