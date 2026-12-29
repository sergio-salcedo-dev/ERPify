<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Session\Application;

use Erpify\Iam\Session\Application\OrganizationsLastUsed;
use Erpify\Iam\Session\Domain\Entity\Session;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Uuid\Domain\InvalidUuidException;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Unit\Iam\Session\Domain\Entity\Mother\SessionMother;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(OrganizationsLastUsed::class)]
final class OrganizationsLastUsedTest extends TestCase
{
    public function testTheLatestComesFirstWhateverBecameOfTheSession(): void
    {
        $earlier = $this->startedAt('2026-07-01T10:00:00+00:00', FixedTenantContext::ORGANIZATION_ID);
        $later = $this->startedAt('2026-07-02T10:00:00+00:00', FixedTenantContext::OTHER_ORGANIZATION_ID);
        $later->revoke();

        $this->assertSame(
            [FixedTenantContext::OTHER_ORGANIZATION_ID, FixedTenantContext::ORGANIZATION_ID],
            (new OrganizationsLastUsed(new InMemorySessionRepository($later, $earlier)))
                ->by(SessionMother::DEFAULT_USER_ID),
        );
    }

    public function testAMalformedIdIsRefused(): void
    {
        $this->expectException(InvalidUuidException::class);

        (new OrganizationsLastUsed(new InMemorySessionRepository()))->by('nobody');
    }

    private function startedAt(string $instant, string $organizationId): Session
    {
        SystemClock::set(FixedClock::at($instant));

        return SessionMother::active(id: Uuid::generate(), organizationId: $organizationId);
    }
}
