<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Organization\Organization\Application;

use Erpify\Organization\Membership\Application\FindUserOrganizationId;
use Erpify\Organization\Membership\Application\ResolveCallerOrganizationId;
use Erpify\Organization\Membership\Domain\Entity\Membership;
use Erpify\Organization\Membership\Domain\Exception\CallerOrganizationNotFound;
use Erpify\Organization\Organization\Application\OrganizationProfileFinder;
use Erpify\Organization\Organization\Domain\Entity\Organization;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Unit\Organization\Membership\Application\InMemoryMembershipRepository;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(OrganizationProfileFinder::class)]
final class OrganizationProfileFinderTest extends TestCase
{
    /**
     * Two organizations exist and the first one saved is NOT the caller's, so a finder answering with "the
     * installation's organization" fails here.
     */
    public function testFindsTheOrganizationTheUserBelongsToAndNotAnotherOne(): void
    {
        $userId = Uuid::generate();
        $organizations = new InMemoryOrganizationRepository();
        $organizations->save(Organization::provision(Uuid::generate(), 'Somebody Else'));

        $theirs = Organization::provision(Uuid::generate(), 'Theirs');
        $organizations->save($theirs);

        $memberships = new InMemoryMembershipRepository();
        $memberships->save(Membership::grant(Uuid::generate(), $userId, (string) $theirs->getId()));

        $found = $this->finder($memberships, $organizations)->ofMember($userId);

        $this->assertSame($theirs, $found);
    }

    public function testAUserWithNoMembershipHasNoOrganizationToRead(): void
    {
        $organizations = new InMemoryOrganizationRepository();
        $organizations->save(Organization::provision(Uuid::generate(), 'ACME'));

        $this->expectException(CallerOrganizationNotFound::class);

        $this->finder(new InMemoryMembershipRepository(), $organizations)->ofMember(Uuid::generate());
    }

    /**
     * The foreign key makes this unreachable, so it is a broken invariant and not the caller's 404: telling
     * a member "you belong to no organization" over a membership row that exists would be a false answer.
     */
    public function testAMembershipNamingNoOrganizationIsABrokenInvariantAndNotANotFound(): void
    {
        $userId = Uuid::generate();
        $memberships = new InMemoryMembershipRepository();
        $memberships->save(Membership::grant(Uuid::generate(), $userId, Uuid::generate()));

        $this->expectException(LogicException::class);

        $this->finder($memberships, new InMemoryOrganizationRepository())->ofMember($userId);
    }

    private function finder(
        InMemoryMembershipRepository $memberships,
        InMemoryOrganizationRepository $organizations,
    ): OrganizationProfileFinder {
        return new OrganizationProfileFinder(
            new ResolveCallerOrganizationId(new FindUserOrganizationId($memberships)),
            $organizations,
        );
    }
}
