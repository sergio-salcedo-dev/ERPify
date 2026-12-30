<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Application;

use Erpify\Iam\Identity\Domain\Entity\OwedAdministratorAlert;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\Enum\AdministratorAlertKind;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Organization\Membership\Application\FindMembershipStanding;
use Erpify\Organization\Membership\Domain\MembershipStanding;

/**
 * The organizations whose administrators have to hear of an alert, as things stand when it is asked: the one it names,
 * or every one the person is something in that makes the alert theirs.
 */
final readonly class AlertedOrganizations
{
    public function __construct(private UserRepository $users, private FindMembershipStanding $memberships)
    {
    }

    /**
     * @return list<string> none when nobody has to be told any more
     */
    public function of(OwedAdministratorAlert $alert): array
    {
        $standings = $this->users->findById($alert->userId()) instanceof User
            ? $this->memberships->allOf($alert->userId())
            : [];
        $named = $alert->organizationId();
        $concerned = null === $named ? $standings : \array_intersect_key($standings, [$named => true]);

        return \array_keys(\array_filter($concerned, static fn (MembershipStanding $standing): bool => match (true) {
            AdministratorAlertKind::SecondStepLock === $alert->kind() => $standing->administers(),
            null === $named => $standing->holdsAdministration(),
            default => true,
        }));
    }
}
