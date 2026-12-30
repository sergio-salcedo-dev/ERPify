<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Organization\Membership\Application;

use Erpify\Iam\Identity\Application\Directory\IdentitySummary;
use Erpify\Organization\Membership\Application\OrganizationMember;
use Erpify\Organization\Membership\Application\OrganizationMemberSearcher;
use Erpify\Organization\Membership\Application\Query\SearchOrganizationMembersQuery;
use Erpify\Organization\Membership\Domain\Entity\Membership;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Search\Domain\Page;
use Erpify\Shared\Search\Domain\SearchCriteria;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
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
    private string $organizationId;

    #[Override]
    protected function setUp(): void
    {
        $this->organizationId = Uuid::generate();
    }

    public function testItPagesTheOrganizationInContext(): void
    {
        $store = new RecordingOrganizationMemberSearchRepository(Page::empty());
        $criteria = new SearchCriteria();

        $this->searcher($store, new RecordingIdentitySummaries())
            ->search(new SearchOrganizationMembersQuery($criteria))
        ;

        $this->assertSame([[$this->organizationId, $criteria]], $store->searches);
    }

    /**
     * The identities of a page are asked for in ONE batch, in the page's order, and each member carries the
     * identity's address beside what its own membership says: the roles and the instant it was granted.
     */
    public function testItComposesAPageWithItsIdentitiesInOneBatch(): void
    {
        $first = $this->member(Role::ADMIN, Role::VIEWER);
        $second = $this->member(Role::VIEWER);
        $identities = new RecordingIdentitySummaries(
            new IdentitySummary($second->userId(), 'second@erpify.test', 'INVITED'),
            new IdentitySummary($first->userId(), 'first@erpify.test', 'ACTIVE'),
        );
        $store = new RecordingOrganizationMemberSearchRepository(
            new Page([$first, $second], true, false, 9, 'next-cursor', null),
        );

        $page = $this->searcher($store, $identities)
            ->search(new SearchOrganizationMembersQuery(new SearchCriteria()))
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
     * Suspended is what the organization did, and it is told only of an account that is in service: an account that is
     * not opens nothing anywhere, whatever the membership says.
     */
    public function testAMemberIsSuspendedUnlessTheirAccountIsOutOfService(): void
    {
        $suspended = $this->member();
        $suspended->suspend();

        $withdrawn = $this->member();
        $withdrawn->suspend();

        $page = $this->searcher(
            new RecordingOrganizationMemberSearchRepository(
                new Page([$suspended, $withdrawn], false, false, null, null, null),
            ),
            new RecordingIdentitySummaries(
                new IdentitySummary($suspended->userId(), 'suspended@erpify.test', 'ACTIVE'),
                new IdentitySummary($withdrawn->userId(), 'withdrawn@erpify.test', 'REVOKED'),
            ),
        )->search(new SearchOrganizationMembersQuery(new SearchCriteria()));

        $this->assertSame(['SUSPENDED', 'REVOKED'], \array_column($page->items, 'status'));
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
            new IdentitySummary($kept->userId(), 'kept@erpify.test', 'ACTIVE'),
        );

        $page = $this->searcher($store, $identities)
            ->search(new SearchOrganizationMembersQuery(new SearchCriteria()))
        ;

        $this->assertCount(1, $page->items);
        $this->assertSame($kept->userId(), $page->items[0]->userId);
        $this->assertTrue($page->hasNext);
        $this->assertSame('next-cursor', $page->nextCursor);
        $this->assertSame('prev-cursor', $page->prevCursor);
    }

    private function member(Role ...$roles): Membership
    {
        return Membership::grant(Uuid::generate(), Uuid::generate(), $this->organizationId, ...$roles);
    }

    private function searcher(
        RecordingOrganizationMemberSearchRepository $store,
        RecordingIdentitySummaries $identities,
    ): OrganizationMemberSearcher {
        return new OrganizationMemberSearcher(
            $store,
            $identities,
            new FixedTenantContext($this->organizationId),
        );
    }
}
