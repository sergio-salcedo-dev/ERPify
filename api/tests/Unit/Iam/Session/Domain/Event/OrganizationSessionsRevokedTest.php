<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Session\Domain\Event;

use DateTimeImmutable;
use Erpify\Iam\Session\Domain\Event\OrganizationSessionsRevoked;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Unit\Iam\Session\Domain\Entity\Mother\SessionMother;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(OrganizationSessionsRevoked::class)]
final class OrganizationSessionsRevokedTest extends TestCase
{
    private const string OCCURRED_ON = '2026-07-10T09:45:00+00:00';

    public function testItIsAboutThePersonAndSaysWhichOrganizationEndedTheirSessions(): void
    {
        $event = new OrganizationSessionsRevoked(
            SessionMother::DEFAULT_USER_ID,
            FixedTenantContext::ORGANIZATION_ID,
            SessionMother::DEFAULT_ID,
            new DateTimeImmutable(self::OCCURRED_ON),
        );
        $read = OrganizationSessionsRevoked::fromPrimitives(
            $event->aggregateId(),
            $event->toPrimitives(),
            $event->eventId(),
            self::OCCURRED_ON,
        );

        $this->assertSame('erpify.iam.session.organization-revoked', $event::eventName());
        $this->assertSame('Iam.Session', $event::aggregateType());
        $this->assertSame(SessionMother::DEFAULT_USER_ID, $event->aggregateId());
        $this->assertSame(['organizationId' => FixedTenantContext::ORGANIZATION_ID], $event->toPrimitives());
        $this->assertSame($event->toPrimitives(), $read->toPrimitives());
        $this->assertSame([$event->aggregateId(), $event->eventId()], [$read->aggregateId(), $read->eventId()]);
        $this->assertSame(self::OCCURRED_ON, $read->occurredOn()->format('c'));
    }
}
