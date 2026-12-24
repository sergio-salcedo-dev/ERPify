<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Organization\Membership\Application;

use Erpify\Organization\Membership\Application\OrganizationMemberSearcher;
use Erpify\Organization\Membership\Application\Query\SearchOrganizationMembersQuery;
use Erpify\Organization\Membership\Domain\Entity\Membership;
use Erpify\Organization\Membership\Domain\Exception\CallerMembershipNotFound;
use Erpify\Shared\Search\Domain\SearchCriteria;
use Erpify\Shared\Uuid\Domain\Uuid;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(OrganizationMemberSearcher::class)]
#[CoversClass(SearchOrganizationMembersQuery::class)]
#[CoversClass(CallerMembershipNotFound::class)]
final class OrganizationMemberSearcherTest extends TestCase
{
    /**
     * Another user's membership to another organization sits in the same store, so a searcher that listed
     * "the first organization it finds" would ask for the wrong one.
     */
    public function testItListsTheOrganizationOfTheCallerAndNoOther(): void
    {
        $callerId = Uuid::generate();
        $callerOrganizationId = Uuid::generate();
        $memberships = new InMemoryMembershipRepository();
        $memberships->save(Membership::grant(Uuid::generate(), Uuid::generate(), Uuid::generate()));
        $memberships->save(Membership::grant(Uuid::generate(), $callerId, $callerOrganizationId));

        $members = new RecordingOrganizationMemberSearchRepository();
        $criteria = new SearchCriteria();

        $page = (new OrganizationMemberSearcher($memberships, $members))
            ->search(new SearchOrganizationMembersQuery($callerId, $criteria))
        ;

        $this->assertSame([[$callerOrganizationId, $criteria]], $members->searches);
        $this->assertSame($members->page, $page);
    }

    public function testACallerWithNoMembershipListsNothingAndAsksTheStoreNothing(): void
    {
        $members = new RecordingOrganizationMemberSearchRepository();
        $searcher = new OrganizationMemberSearcher(new InMemoryMembershipRepository(), $members);

        try {
            $searcher->search(new SearchOrganizationMembersQuery(Uuid::generate(), new SearchCriteria()));
            $this->fail('A caller with no membership must be refused.');
        } catch (CallerMembershipNotFound $refusal) {
            $this->assertSame('caller-membership-not-found', $refusal->type());
            $this->assertSame([], $refusal->context());
        }

        $this->assertSame([], $members->searches);
    }
}
