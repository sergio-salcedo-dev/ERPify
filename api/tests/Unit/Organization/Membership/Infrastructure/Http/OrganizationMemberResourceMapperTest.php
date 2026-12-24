<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Organization\Membership\Infrastructure\Http;

use DateTimeImmutable;
use Erpify\Organization\Membership\Application\Resource\OrganizationMemberResource;
use Erpify\Organization\Membership\Domain\Projection\OrganizationMemberRow;
use Erpify\Organization\Membership\Infrastructure\Http\OrganizationMemberResourceMapper;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Search\Domain\Page;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(OrganizationMemberResourceMapper::class)]
#[CoversClass(OrganizationMemberResource::class)]
final class OrganizationMemberResourceMapperTest extends TestCase
{
    private const string MEMBERSHIP_ID = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a01';

    private const string USER_ID = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a02';

    /**
     * The membership's own id positions the cursor and addresses nothing a client can call, so it is absent
     * from the wire: the exact key set is asserted, not a subset of it.
     */
    public function testAMemberIsAddressedByTheIdentityItBindsAndNeverByTheMembershipId(): void
    {
        $resource = (new OrganizationMemberResourceMapper())->toResource($this->row());

        $this->assertSame(
            [
                'userId' => self::USER_ID,
                'email' => 'member@erpify.test',
                'status' => 'ADMIN',
                'roles' => ['ADMIN', 'VIEWER'],
                'joinedAt' => '2031-05-04T10:20:30+00:00',
            ],
            \get_object_vars($resource),
        );
    }

    public function testThePageKeepsItsNavigationAndMapsEveryRow(): void
    {
        $page = new Page([$this->row(), $this->row()], true, false, 7, 'next-cursor', null);

        $mapped = (new OrganizationMemberResourceMapper())->toPage($page);

        $this->assertCount(2, $mapped->items);
        $this->assertContainsOnlyInstancesOf(OrganizationMemberResource::class, $mapped->items);
        $this->assertTrue($mapped->hasNext);
        $this->assertFalse($mapped->hasPrev);
        $this->assertSame(7, $mapped->count);
        $this->assertSame('next-cursor', $mapped->nextCursor);
        $this->assertNull($mapped->prevCursor);
    }

    private function row(): OrganizationMemberRow
    {
        return new OrganizationMemberRow(
            self::MEMBERSHIP_ID,
            self::USER_ID,
            'member@erpify.test',
            ['ADMIN', 'VIEWER'],
            Role::ADMIN,
            new DateTimeImmutable('2031-05-04T10:20:30+00:00'),
        );
    }
}
