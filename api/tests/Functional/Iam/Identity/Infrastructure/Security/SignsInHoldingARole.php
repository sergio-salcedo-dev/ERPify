<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity\Infrastructure\Security;

use Erpify\Iam\Identity\Infrastructure\Security\ActiveMembership;
use Erpify\Iam\Identity\Infrastructure\Security\SecurityUser;
use Erpify\Organization\Membership\Domain\Enum\MembershipStatus;
use Erpify\Organization\Membership\Domain\MembershipStanding;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\DataFixtures\UserFixtureFactory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Somebody signed in inside a request that has read their membership, for a question put to the wired voters and not to
 * a route. Nothing is stored.
 */
trait SignsInHoldingARole
{
    private function signIn(KernelBrowser $client, Role $role): void
    {
        $person = UserFixtureFactory::create(Uuid::generate(), 'somebody@erpify.test', 'a-password');
        $client->loginUser(new SecurityUser($person), 'main');

        $requests = self::getContainer()->get(RequestStack::class);
        self::assertInstanceOf(RequestStack::class, $requests);

        while ($requests->getCurrentRequest() instanceof Request) {
            $requests->pop();
        }

        $request = new Request();
        $standing = new MembershipStanding(MembershipStatus::ACTIVE, [$role]);
        ActiveMembership::bind($request, (string) $person->getId(), $standing, false);
        $requests->push($request);
    }
}
