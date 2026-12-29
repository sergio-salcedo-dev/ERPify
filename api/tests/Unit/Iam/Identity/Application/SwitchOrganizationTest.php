<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Erpify\Iam\Identity\Application\SwitchOrganization;
use Erpify\Iam\Session\Application\MoveSessionToOrganization;
use Erpify\Iam\Session\Domain\SessionId;
use Erpify\Iam\Session\Domain\SubjectAdmission;
use Erpify\Organization\Membership\Domain\Exception\MembershipNotFound;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Unit\Iam\Session\Application\InlineTransactionManager;
use Erpify\Tests\Unit\Iam\Session\Application\InMemorySessionRepository;
use Erpify\Tests\Unit\Iam\Session\Application\RecordingCurrentSessionReference;
use Erpify\Tests\Unit\Iam\Session\Application\RecordingEventBus;
use Erpify\Tests\Unit\Iam\Session\Application\RecordingSessionSubjectLock;
use Erpify\Tests\Unit\Iam\Session\Domain\Entity\Mother\SessionMother;
use Erpify\Tests\Unit\Organization\Membership\Application\HeldMembershipMother;
use Erpify\Tests\Unit\Organization\Membership\Application\HeldMemberships;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the real collaborators over in-memory stores
 */
#[CoversClass(SwitchOrganization::class)]
final class SwitchOrganizationTest extends TestCase
{
    private const string HERE = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4b01';

    private const string THERE = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4b02';

    private const string SUSPENDED = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4b03';

    private InMemorySessionRepository $sessions;

    private RecordingSessionSubjectLock $lock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sessions = new InMemorySessionRepository(
            SessionMother::active(organizationId: FixedTenantContext::ORGANIZATION_ID),
        );
        $this->lock = new RecordingSessionSubjectLock();
    }

    public function testNamingAMembershipOpensASessionInItsOrganization(): void
    {
        $this->assertTrue($this->switchTo(\strtoupper(self::THERE)));

        $active = $this->sessions->findByUserId(SessionMother::DEFAULT_USER_ID);
        $this->assertCount(1, $active);
        $this->assertSame(FixedTenantContext::OTHER_ORGANIZATION_ID, $active[0]->organizationId());
    }

    public function testNamingTheOneTheyAreInChangesNothing(): void
    {
        $this->assertFalse($this->switchTo(self::HERE));
        $this->assertSame([], $this->sessions->saved);
    }

    public function testWhateverTheyNameNothingIsLeftToAsk(): void
    {
        foreach ([self::HERE, self::THERE] as $named) {
            $owing = SessionMother::active(organizationId: FixedTenantContext::ORGANIZATION_ID);
            $owing->oweChoice();
            $this->sessions = new InMemorySessionRepository($owing);

            $this->switchTo($named);

            $live = $this->sessions->findByUserId(SessionMother::DEFAULT_USER_ID);
            $this->assertCount(1, $live);
            $this->assertFalse($live[0]->isChoiceOwed());
        }
    }

    /** One answer for all of them: which of the two it was is nobody's to learn. */
    #[DataProvider('provideAMembershipTheyMayNotWorkUnderIsNotFoundCases')]
    public function testAMembershipTheyMayNotWorkUnderIsNotFound(string $membershipId): void
    {
        $this->expectException(MembershipNotFound::class);

        $this->switchTo($membershipId);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideAMembershipTheyMayNotWorkUnderIsNotFoundCases(): iterable
    {
        yield 'suspended' => [self::SUSPENDED];
        yield "somebody else's, or of nobody" => ['0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4bff'];
        yield 'the id of an organization' => [FixedTenantContext::OTHER_ORGANIZATION_ID];
    }

    public function testASuspensionThatArrivedFirstIsTheSameAnswer(): void
    {
        $this->lock->admission = SubjectAdmission::Suspended;

        $this->expectException(MembershipNotFound::class);

        $this->switchTo(self::THERE);
    }

    private function switchTo(string $membershipId): bool
    {
        return (new SwitchOrganization(
            new HeldMemberships(
                HeldMembershipMother::activeIn(FixedTenantContext::ORGANIZATION_ID, self::HERE),
                HeldMembershipMother::activeIn(FixedTenantContext::OTHER_ORGANIZATION_ID, self::THERE),
                HeldMembershipMother::suspendedIn(SessionMother::DEFAULT_ORG_ID, self::SUSPENDED),
            ),
            new MoveSessionToOrganization(
                $this->sessions,
                new RecordingCurrentSessionReference(),
                new RecordingEventBus(),
                new InlineTransactionManager(),
                $this->lock,
            ),
        ))->to(
            $membershipId,
            SessionId::fromString(SessionMother::DEFAULT_ID),
            SessionMother::DEFAULT_USER_ID,
            FixedTenantContext::ORGANIZATION_ID,
        );
    }
}
