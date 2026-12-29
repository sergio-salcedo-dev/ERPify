<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Organization\Organization\Application;

use Erpify\Organization\Organization\Application\OrganizationProfileFinder;
use Erpify\Organization\Organization\Domain\Entity\Organization;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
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
     * Two organizations exist and the first one saved is NOT the one in context, so a finder answering with "the
     * installation's organization" fails here.
     */
    public function testFindsTheOrganizationInContextAndNotAnotherOne(): void
    {
        $organizations = new InMemoryOrganizationRepository();
        $organizations->save(Organization::provision(FixedTenantContext::OTHER_ORGANIZATION_ID, 'Somebody Else'));
        $ours = Organization::provision(FixedTenantContext::ORGANIZATION_ID, 'Ours');
        $organizations->save($ours);

        $this->assertSame($ours, (new OrganizationProfileFinder($organizations, new FixedTenantContext()))->current());
    }

    /**
     * The foreign key of the session that put it in context makes this unreachable, so it is a broken invariant and
     * not an answer to the caller.
     */
    public function testAnOrganizationInContextThatDoesNotExistIsABrokenInvariant(): void
    {
        $this->expectException(LogicException::class);

        (new OrganizationProfileFinder(new InMemoryOrganizationRepository(), new FixedTenantContext()))->current();
    }
}
