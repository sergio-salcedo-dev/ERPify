<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Infrastructure\Http;

use Erpify\Iam\Identity\Application\Resource\ActiveSessionView;
use Erpify\Iam\Identity\Application\Resource\MembershipResource;
use Erpify\Iam\Identity\Infrastructure\Http\ActiveSessionViewFactory;
use Erpify\Iam\Identity\Infrastructure\Security\OrganizationChoice;
use Erpify\Iam\Session\Domain\SessionId;
use Erpify\Iam\Session\Domain\SessionTag;
use Erpify\Iam\Session\Infrastructure\Security\AdmittedSessionProvider;
use Erpify\Organization\Membership\Application\HeldMembership;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Unit\Iam\Session\Application\InMemorySessionRepository;
use Erpify\Tests\Unit\Iam\Session\Application\RecordingCurrentSessionReference;
use Erpify\Tests\Unit\Iam\Session\Domain\Entity\Mother\SessionMother;
use Erpify\Tests\Unit\Organization\Membership\Application\HeldMembershipMother;
use Erpify\Tests\Unit\Organization\Membership\Application\HeldMemberships;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the real collaborators over in-memory stores
 */
#[CoversClass(ActiveSessionViewFactory::class)]
#[CoversClass(OrganizationChoice::class)]
final class ActiveSessionViewFactoryTest extends TestCase
{
    private const string HERE = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4b01';

    private const string THERE = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4b02';

    public function testItListsWhereThePersonMayWorkAndSaysWhichOneThisIs(): void
    {
        $view = $this->view(
            owed: true,
            held: [
                HeldMembershipMother::activeIn(FixedTenantContext::ORGANIZATION_ID, self::HERE, 'Here'),
                HeldMembershipMother::suspendedIn(SessionMother::DEFAULT_ORG_ID),
                HeldMembershipMother::activeIn(FixedTenantContext::OTHER_ORGANIZATION_ID, self::THERE, 'There'),
            ],
        );

        $this->assertSame([
            [self::HERE, 'Here', true],
            [self::THERE, 'There', false],
        ], \array_map(
            static fn (MembershipResource $one): array => [$one->id, $one->organizationName, $one->active],
            $view->memberships,
        ));
        $this->assertTrue($view->chooseOrganization);
        $this->assertSame(SessionTag::of(SessionId::fromString(SessionMother::DEFAULT_ID)), $view->sessionTag);
    }

    public function testNothingIsAskedOfSomebodyWithOnePlaceLeftNorOfSomebodyWhoAnswered(): void
    {
        $here = HeldMembershipMother::activeIn(FixedTenantContext::ORGANIZATION_ID);

        $this->assertFalse($this->view(true, [$here])->chooseOrganization);
        $this->assertFalse($this->view(false, [
            $here,
            HeldMembershipMother::activeIn(FixedTenantContext::OTHER_ORGANIZATION_ID),
        ])->chooseOrganization);
    }

    /**
     * @param list<HeldMembership> $held
     */
    private function view(bool $owed, array $held): ActiveSessionView
    {
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));
        OrganizationChoice::owe($request);

        if (!$owed) {
            OrganizationChoice::settle($request);
        }

        $sessions = new InMemorySessionRepository(
            SessionMother::active(organizationId: FixedTenantContext::ORGANIZATION_ID),
        );
        $current = new RecordingCurrentSessionReference(SessionId::fromString(SessionMother::DEFAULT_ID));

        return (new ActiveSessionViewFactory(
            new AdmittedSessionProvider($current, $sessions),
            new HeldMemberships(...$held),
        ))->of($request);
    }
}
