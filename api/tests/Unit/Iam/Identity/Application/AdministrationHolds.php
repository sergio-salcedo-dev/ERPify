<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Erpify\Iam\Identity\Application\AdministeredOrganizations;
use Erpify\Iam\Identity\Application\AdministrationLock;
use Erpify\Iam\Identity\Domain\Repository\ActiveAdministratorDirectory;
use Erpify\Organization\Membership\Application\FindMembershipStanding;
use Erpify\Shared\Audit\Domain\ActorContext;
use Erpify\Tests\Double\Tenancy\RecordingOrganizationScope;
use Erpify\Tests\Unit\Organization\Membership\Application\InMemoryMembershipRepository;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\FixedActorContextFactory;

/**
 * The real {@see AdministeredOrganizations} over the directory and the memberships a test reads.
 *
 * @internal
 */
final readonly class AdministrationHolds
{
    public static function by(
        ActorContext $actor,
        ActiveAdministratorDirectory $directory,
        InMemoryMembershipRepository $memberships,
        ?RecordingOrganizationScope $scope = null,
    ): AdministeredOrganizations {
        $actors = new FixedActorContextFactory($actor);

        return new AdministeredOrganizations(
            new AdministrationLock($directory, $actors),
            $directory,
            new FindMembershipStanding($memberships),
            $scope ?? new RecordingOrganizationScope(),
            $actors,
        );
    }
}
