<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Organization\Organization\Application;

use Erpify\Organization\Membership\Application\FindUserOrganizationId;
use Erpify\Organization\Membership\Domain\Entity\Membership;
use Erpify\Organization\Organization\Application\OrganizationProfileFinder;
use Erpify\Organization\Organization\Domain\Entity\Organization;
use Erpify\Organization\Organization\Domain\Exception\OrganizationNotFound;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Unit\Organization\Membership\Application\InMemoryMembershipRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(OrganizationProfileFinder::class)]
#[CoversClass(OrganizationNotFound::class)]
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

        $this->expectExceptionObject(OrganizationNotFound::forCaller());

        $this->finder(new InMemoryMembershipRepository(), $organizations)->ofMember(Uuid::generate());
    }

    public function testAMembershipNamingNoOrganizationReadsAsNotFound(): void
    {
        $userId = Uuid::generate();
        $memberships = new InMemoryMembershipRepository();
        $memberships->save(Membership::grant(Uuid::generate(), $userId, Uuid::generate()));

        $this->expectException(OrganizationNotFound::class);

        $this->finder($memberships, new InMemoryOrganizationRepository())->ofMember($userId);
    }

    public function testTheRefusalNamesNoPerson(): void
    {
        $refusal = OrganizationNotFound::forCaller();

        $this->assertSame('organization-not-found', $refusal->type());
        $this->assertSame([], $refusal->context());
    }

    private function finder(
        InMemoryMembershipRepository $memberships,
        InMemoryOrganizationRepository $organizations,
    ): OrganizationProfileFinder {
        return new OrganizationProfileFinder(new FindUserOrganizationId($memberships), $organizations);
    }
}
