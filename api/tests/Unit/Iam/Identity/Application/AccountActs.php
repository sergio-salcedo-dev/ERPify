<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Erpify\Iam\Identity\Application\AccountActPolicy;
use Erpify\Iam\Identity\Application\AdministrationLock;
use Erpify\Iam\Identity\Application\OrganizationPeople;
use Erpify\Organization\Membership\Application\OrganizationMembers;
use Erpify\Shared\Audit\Domain\ActorContext;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Unit\Organization\Membership\Application\InMemoryMembershipRepository;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\FixedActorContextFactory;
use Erpify\Tests\Unit\Shared\Persistence\Double\LockOrderJournal;

/**
 * The real {@see AccountActPolicy} as an administrator meets it, over a person who is in no other organization or in
 * one more.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") everything the policy asks, in memory
 */
final readonly class AccountActs
{
    public static function onAPersonOfNoOtherOrganization(?LockOrderJournal $journal = null): AccountActPolicy
    {
        return self::over(new InMemoryMembershipRepository(), journal: $journal);
    }

    /** Whoever acts stopped administering the organization after the route had admitted them. */
    public static function byWhoeverStoppedAdministering(?OrganizationPeople $people = null): AccountActPolicy
    {
        return self::over(
            new InMemoryMembershipRepository(),
            $people,
            administrators: new InMemoryActiveAdministratorDirectory([]),
        );
    }

    public static function onAPersonOfAnotherOrganizationToo(string $userId): AccountActPolicy
    {
        $memberships = new InMemoryMembershipRepository();
        $memberships->join($userId, FixedTenantContext::OTHER_ORGANIZATION_ID);

        return self::over($memberships);
    }

    /** The person left the organization after the route had asked for them. */
    public static function onAPersonWhoLeft(): AccountActPolicy
    {
        return self::over(new InMemoryMembershipRepository(), new ListedOrganizationPeople());
    }

    /** Whoever erases or resets from the console. */
    public static function ofTheOperator(): AccountActPolicy
    {
        return self::over(new InMemoryMembershipRepository(), actor: ActorContext::system());
    }

    private static function over(
        InMemoryMembershipRepository $memberships,
        ?OrganizationPeople $people = null,
        ?ActorContext $actor = null,
        ?InMemoryActiveAdministratorDirectory $administrators = null,
        ?LockOrderJournal $journal = null,
    ): AccountActPolicy {
        $actorId = Uuid::generate();
        $administrators ??= new InMemoryActiveAdministratorDirectory([$actorId => true]);
        $administrators->lockOrderJournal = $journal;

        $actorContext = new FixedActorContextFactory($actor ?? ActorContext::forUser($actorId));

        return new AccountActPolicy(
            $people ?? new EverybodyIsOfTheOrganization(),
            new OrganizationMembers($memberships, new FixedTenantContext()),
            $actorContext,
            new AdministrationLock($administrators, $actorContext),
        );
    }
}
