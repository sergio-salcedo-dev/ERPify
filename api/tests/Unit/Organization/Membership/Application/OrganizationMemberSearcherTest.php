<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Organization\Membership\Application;

use Erpify\Iam\Identity\Application\Directory\IdentitySummary;
use Erpify\Organization\Membership\Application\FindUserOrganizationId;
use Erpify\Organization\Membership\Application\OrganizationMember;
use Erpify\Organization\Membership\Application\OrganizationMemberSearcher;
use Erpify\Organization\Membership\Application\Query\SearchOrganizationMembersQuery;
use Erpify\Organization\Membership\Application\ResolveCallerOrganizationId;
use Erpify\Organization\Membership\Domain\Entity\Membership;
use Erpify\Organization\Membership\Domain\Exception\CallerOrganizationNotFound;
use Erpify\Shared\Search\Domain\Page;
use Erpify\Shared\Search\Domain\SearchCriteria;
use Erpify\Shared\Uuid\Domain\Uuid;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(OrganizationMemberSearcher::class)]
#[CoversClass(OrganizationMember::class)]
#[CoversClass(SearchOrganizationMembersQuery::class)]
final class OrganizationMemberSearcherTest extends TestCase
{
    private string $callerId;

    private string $organizationId;

    private InMemoryMembershipRepository $memberships;

    #[Override]
    protected function setUp(): void
    {
        $this->callerId = Uuid::generate();
        $this->organizationId = Uuid::generate();
        $this->memberships = new InMemoryMembershipRepository();
        // Another user's membership to another organization sits in the same store, so a searcher that
        // listed "the first organization it finds" would ask for the wrong one.
        $this->memberships->save(Membership::grant(Uuid::generate(), Uuid::generate(), Uuid::generate()));
        $this->memberships->save(Membership::grant(Uuid::generate(), $this->callerId, $this->organizationId));
    }

    public function testItPagesTheOrganizationOfTheCallerAndNoOther(): void
    {
        $store = new RecordingOrganizationMemberSearchRepository(Page::empty());
        $criteria = new SearchCriteria();

        $this->searcher($store, new RecordingIdentitySummaries())
            ->search(new SearchOrganizationMembersQuery($this->callerId, $criteria))
        ;

        $this->assertSame([[$this->organizationId, $criteria]], $store->searches);
    }

    /**
     * The identities of a page are asked for in ONE batch, in the page's order, and each member carries the
     * identity's display data beside the instant its own membership was granted.
     */
    public function testItComposesAPageWithItsIdentitiesInOneBatch(): void
    {
        $first = Membership::grant(Uuid::generate(), Uuid::generate(), $this->organizationId);
        $second = Membership::grant(Uuid::generate(), Uuid::generate(), $this->organizationId);
        $identities = new RecordingIdentitySummaries(
            new IdentitySummary($second->userId(), 'second@erpify.test', 'INVITED', ['VIEWER']),
            new IdentitySummary($first->userId(), 'first@erpify.test', 'ACTIVE', ['ADMIN', 'VIEWER']),
        );
        $store = new RecordingOrganizationMemberSearchRepository(
            new Page([$first, $second], true, false, 9, 'next-cursor', null),
        );

        $page = $this->searcher($store, $identities)
            ->search(new SearchOrganizationMembersQuery($this->callerId, new SearchCriteria()))
        ;

        $this->assertSame([[$first->userId(), $second->userId()]], $identities->batches);
        $this->assertSame(
            [
                [
                    'userId' => $first->userId(),
                    'email' => 'first@erpify.test',
                    'status' => 'ACTIVE',
                    'roles' => ['ADMIN', 'VIEWER'],
                    'joinedAt' => $first->getCreatedAt(),
                ],
                [
                    'userId' => $second->userId(),
                    'email' => 'second@erpify.test',
                    'status' => 'INVITED',
                    'roles' => ['VIEWER'],
                    'joinedAt' => $second->getCreatedAt(),
                ],
            ],
            \array_map(\get_object_vars(...), $page->items),
        );
        $this->assertTrue($page->hasNext);
        $this->assertFalse($page->hasPrev);
        $this->assertSame(9, $page->count);
        $this->assertSame('next-cursor', $page->nextCursor);
        $this->assertNull($page->prevCursor);
    }

    /**
     * A membership binding nobody is not a member to show. The page gets shorter and keeps the navigation of
     * the membership page it came from, so the reader can still go on.
     */
    public function testAMembershipWhoseIdentityIsGoneIsLeftOutAndTheNavigationIsKept(): void
    {
        $kept = Membership::grant(Uuid::generate(), Uuid::generate(), $this->organizationId);
        $orphan = Membership::grant(Uuid::generate(), Uuid::generate(), $this->organizationId);
        $store = new RecordingOrganizationMemberSearchRepository(
            new Page([$orphan, $kept], true, true, null, 'next-cursor', 'prev-cursor'),
        );
        $identities = new RecordingIdentitySummaries(
            new IdentitySummary($kept->userId(), 'kept@erpify.test', 'ACTIVE', []),
        );

        $page = $this->searcher($store, $identities)
            ->search(new SearchOrganizationMembersQuery($this->callerId, new SearchCriteria()))
        ;

        $this->assertCount(1, $page->items);
        $this->assertSame($kept->userId(), $page->items[0]->userId);
        $this->assertTrue($page->hasNext);
        $this->assertSame('next-cursor', $page->nextCursor);
        $this->assertSame('prev-cursor', $page->prevCursor);
    }

    public function testACallerWithNoMembershipIsRefusedBeforeAnyStoreIsAsked(): void
    {
        $store = new RecordingOrganizationMemberSearchRepository(Page::empty());
        $identities = new RecordingIdentitySummaries();

        try {
            $this->searcher($store, $identities)
                ->search(new SearchOrganizationMembersQuery(Uuid::generate(), new SearchCriteria()))
            ;
            $this->fail('A caller with no membership must be refused.');
        } catch (CallerOrganizationNotFound) {
            $this->assertSame([], $store->searches);
            $this->assertSame([], $identities->batches);
        }
    }

    private function searcher(
        RecordingOrganizationMemberSearchRepository $store,
        RecordingIdentitySummaries $identities,
    ): OrganizationMemberSearcher {
        return new OrganizationMemberSearcher(
            new ResolveCallerOrganizationId(new FindUserOrganizationId($this->memberships)),
            $store,
            $identities,
        );
    }
}
