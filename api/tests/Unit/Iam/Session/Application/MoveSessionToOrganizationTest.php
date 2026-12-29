<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Session\Application;

use Erpify\Iam\Session\Application\MoveSessionToOrganization;
use Erpify\Iam\Session\Domain\Entity\Session;
use Erpify\Iam\Session\Domain\Enum\SessionStatus;
use Erpify\Iam\Session\Domain\Event\SessionRevoked;
use Erpify\Iam\Session\Domain\Event\SessionStarted;
use Erpify\Iam\Session\Domain\SessionId;
use Erpify\Iam\Session\Domain\SubjectAdmission;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Unit\Iam\Session\Domain\Entity\Mother\SessionMother;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the real collaborators over in-memory stores
 */
#[CoversClass(MoveSessionToOrganization::class)]
final class MoveSessionToOrganizationTest extends TestCase
{
    private RecordingEventBus $events;

    private RecordingSessionSubjectLock $lock;

    private RecordingCurrentSessionReference $browser;

    private SessionId $current;

    protected function setUp(): void
    {
        parent::setUp();
        $this->events = new RecordingEventBus();
        $this->lock = new RecordingSessionSubjectLock();
        $this->current = SessionId::fromString(SessionMother::DEFAULT_ID);
        $this->browser = new RecordingCurrentSessionReference($this->current);
    }

    public function testTheBrowserGoesOnInANewSessionThatEndsWhenTheOldOneWouldHave(): void
    {
        $old = SessionMother::active();
        $old->pullDomainEvents();

        $sessions = new InMemorySessionRepository($old);

        $this->assertTrue($this->move($sessions));

        $opened = $this->browser->get();
        $this->assertInstanceOf(SessionId::class, $opened);
        $this->assertFalse($opened->equals($this->current));
        $new = $sessions->findActiveById($opened);
        $this->assertInstanceOf(Session::class, $new);
        $this->assertSame(FixedTenantContext::OTHER_ORGANIZATION_ID, $new->organizationId());
        $this->assertSame($old->userId(), $new->userId());
        $this->assertSame($old->expiresAt(), $new->expiresAt(), 'moving proves nothing, so it prolongs nothing');
        $this->assertSame(SessionStatus::REVOKED, $old->status());
        $this->assertSame(
            [SessionRevoked::class, SessionStarted::class],
            \array_map(static fn (object $event): string => $event::class, $this->events->publishedEvents),
        );
        $this->assertSame(['holdForAdmission'], $this->lock->methodsCalled());
        $this->assertSame([FixedTenantContext::OTHER_ORGANIZATION_ID], $this->lock->organizationsAskedAbout);
    }

    #[DataProvider('provideWhoeverMayNotWorkThereNowStaysWhereTheyAreCases')]
    public function testWhoeverMayNotWorkThereNowStaysWhereTheyAre(SubjectAdmission $admission): void
    {
        $this->lock->admission = $admission;
        $this->assertNothingMoves(new InMemorySessionRepository(SessionMother::active()));
    }

    /**
     * @return iterable<string, array{SubjectAdmission}>
     */
    public static function provideWhoeverMayNotWorkThereNowStaysWhereTheyAreCases(): iterable
    {
        yield 'suspended there' => [SubjectAdmission::Suspended];
        yield 'an account closed' => [SubjectAdmission::Deactivated];
        yield 'erased' => [SubjectAdmission::Gone];
    }

    public function testASessionEndedMeanwhileOpensNothing(): void
    {
        $this->assertNothingMoves(new InMemorySessionRepository());
    }

    public function testASessionOfSomebodyElseIsNotMoved(): void
    {
        $this->assertNothingMoves(new InMemorySessionRepository(SessionMother::active(userId: Uuid::generate())));
    }

    private function assertNothingMoves(InMemorySessionRepository $sessions): void
    {
        $this->assertFalse($this->move($sessions));
        $this->assertSame([], $sessions->saved);
        $this->assertSame([], $this->events->publishedEvents);
        $this->assertTrue($this->browser->get()?->equals($this->current));
    }

    private function move(InMemorySessionRepository $sessions): bool
    {
        return (new MoveSessionToOrganization(
            $sessions,
            $this->browser,
            $this->events,
            new InlineTransactionManager(),
            $this->lock,
        ))->move($this->current, SessionMother::DEFAULT_USER_ID, FixedTenantContext::OTHER_ORGANIZATION_ID);
    }
}
