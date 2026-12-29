<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Session\Application;

use Erpify\Iam\Session\Application\RevokeOrganizationSessions;
use Erpify\Iam\Session\Domain\Event\OrganizationSessionsRevoked;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Uuid\Domain\InvalidUuidException;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Unit\Iam\Session\Domain\Entity\Mother\SessionMother;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(RevokeOrganizationSessions::class)]
final class RevokeOrganizationSessionsTest extends TestCase
{
    private const string ELSEWHERE_ID = '0190c1d2-e3f4-7a5b-8c6d-1e2f3a4b5c7e';

    private RecordingEventBus $events;

    private RecordingSessionSubjectLock $lock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->events = new RecordingEventBus();
        $this->lock = new RecordingSessionSubjectLock();
    }

    public function testTheSessionsHeldInTheOrganizationInContextEndAndTheOthersGoOn(): void
    {
        $here = SessionMother::active(organizationId: FixedTenantContext::ORGANIZATION_ID);
        $elsewhere = SessionMother::active(
            id: self::ELSEWHERE_ID,
            organizationId: FixedTenantContext::OTHER_ORGANIZATION_ID,
        );
        $sessions = new InMemorySessionRepository($here, $elsewhere);

        $this->useCase($sessions)->revoke(SessionMother::DEFAULT_USER_ID);

        $this->assertSame([$elsewhere], $sessions->findByUserId(SessionMother::DEFAULT_USER_ID));
        $this->assertSame(['holdsLive'], $this->lock->methodsCalled());
        $this->assertCount(1, $this->events->publishedEvents);
        $this->assertInstanceOf(OrganizationSessionsRevoked::class, $this->events->publishedEvents[0]);
        $this->assertSame(
            ['organizationId' => FixedTenantContext::ORGANIZATION_ID],
            $this->events->publishedEvents[0]->toPrimitives(),
        );
    }

    public function testNothingIsToldWhenNoSessionEnded(): void
    {
        $sessions = new InMemorySessionRepository();

        $this->useCase($sessions)->revoke(SessionMother::DEFAULT_USER_ID);

        $this->assertCount(1, $sessions->revokeInCalls);
        $this->assertSame([], $this->events->publishedEvents);
    }

    public function testAPersonErasedMeanwhileIsLeftAlone(): void
    {
        $sessions = new InMemorySessionRepository();
        $this->lock->live = false;

        $this->useCase($sessions)->revoke(SessionMother::DEFAULT_USER_ID);

        $this->assertSame([], $sessions->revokeInCalls);
    }

    public function testAMalformedIdIsRefusedBeforeAnythingIsHeld(): void
    {
        $this->expectException(InvalidUuidException::class);

        try {
            $this->useCase(new InMemorySessionRepository())->revoke('nobody');
        } finally {
            $this->assertSame([], $this->lock->calls);
        }
    }

    private function useCase(InMemorySessionRepository $sessions): RevokeOrganizationSessions
    {
        return new RevokeOrganizationSessions(
            $sessions,
            $this->events,
            new InlineTransactionManager(),
            new FixedClock(SystemClock::now()),
            $this->lock,
            new FixedTenantContext(),
        );
    }
}
