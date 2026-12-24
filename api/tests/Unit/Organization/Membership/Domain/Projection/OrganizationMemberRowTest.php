<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Organization\Membership\Domain\Projection;

use DateTimeImmutable;
use Erpify\Organization\Membership\Domain\Projection\OrganizationMemberRow;
use Erpify\Shared\Access\Domain\Role;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(OrganizationMemberRow::class)]
final class OrganizationMemberRowTest extends TestCase
{
    /**
     * The row is handed whichever backed enum the identity's context maps its state to. Any backed enum
     * stands in for it here, which is the point: the row depends on none in particular.
     */
    public function testItKeepsTheValueOfTheStateItIsHanded(): void
    {
        $row = new OrganizationMemberRow(
            '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a01',
            '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a02',
            'member@erpify.test',
            ['VIEWER'],
            Role::MANAGER,
            new DateTimeImmutable('2031-05-04T10:20:30+00:00'),
        );

        $this->assertSame('MANAGER', $row->status);
    }
}
