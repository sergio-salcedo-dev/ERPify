<?php

declare(strict_types=1);

namespace Erpify\Organization\Membership\Application;

use Erpify\Organization\Membership\Domain\Entity\Membership;
use Erpify\Organization\Membership\Domain\Exception\InvalidMembershipTransition;
use Erpify\Organization\Membership\Domain\Exception\NotAMember;
use Erpify\Organization\Membership\Domain\MembershipStanding;
use Erpify\Organization\Membership\Domain\Repository\MembershipRepository;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Event\Domain\EventBus;
use Erpify\Shared\Tenancy\Application\TenantContext;
use Erpify\Shared\Tenancy\Application\TenantNotInContext;

/**
 * Published use case for what an organization may change about one of its people: their roles in it, and whether they
 * may work in it. It acts for the organization in context and takes no other, so it cannot reach what the person is
 * anywhere else.
 *
 * It changes and publishes, and decides nothing: who may ask, whether an administrator would be left and what is
 * written in the trail belong to the context that owns the act. Call it inside that act's transaction, after
 * {@see standingForUpdate()}, which is what makes the person still a member while the rest is decided.
 */
final readonly class ChangeMembership
{
    public function __construct(
        private MembershipRepository $memberships,
        private EventBus $eventBus,
        private TenantContext $tenant,
    ) {
    }

    /**
     * What the person is here, with the row held until the transaction ends; `null` when they are not a member.
     *
     * @throws TenantNotInContext when the unit of work acts for no organization
     */
    public function standingForUpdate(string $userId): ?MembershipStanding
    {
        return $this->held($userId)?->standing();
    }

    /**
     * @throws NotAMember         when the person is not a member of the organization in context
     * @throws TenantNotInContext when the unit of work acts for no organization
     */
    public function assignRoles(string $userId, Role ...$roles): void
    {
        $this->change($userId, static function (Membership $membership) use ($roles): void {
            $membership->changeRoles(...$roles);
        });
    }

    /**
     * @throws InvalidMembershipTransition when the person is suspended already
     * @throws NotAMember                  when the person is not a member of the organization in context
     * @throws TenantNotInContext          when the unit of work acts for no organization
     */
    public function suspend(string $userId): void
    {
        $this->change($userId, static function (Membership $membership): void {
            $membership->suspend();
        });
    }

    /**
     * @throws InvalidMembershipTransition when the person is not suspended
     * @throws NotAMember                  when the person is not a member of the organization in context
     * @throws TenantNotInContext          when the unit of work acts for no organization
     */
    public function reinstate(string $userId): void
    {
        $this->change($userId, static function (Membership $membership): void {
            $membership->reinstate();
        });
    }

    /**
     * @param callable(Membership): void $change
     */
    private function change(string $userId, callable $change): void
    {
        $membership = $this->held($userId) ?? throw new NotAMember($userId);

        $change($membership);

        $this->memberships->save($membership);
        $this->eventBus->publish(...$membership->pullDomainEvents());
    }

    private function held(string $userId): ?Membership
    {
        return $this->memberships->findInForUpdate($this->tenant->organizationId(), $userId);
    }
}
