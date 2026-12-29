<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Erpify\Iam\Identity\Application\ChooseSignInOrganization;
use Erpify\Iam\Identity\Application\SignInOrganization;
use Erpify\Iam\Session\Application\OrganizationsLastOpened;
use Erpify\Organization\Membership\Application\HeldMembership;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use Erpify\Tests\Unit\Iam\Session\Application\InMemorySessionRepository;
use Erpify\Tests\Unit\Iam\Session\Domain\Entity\Mother\SessionMother;
use Erpify\Tests\Unit\Organization\Membership\Application\HeldMembershipMother;
use Erpify\Tests\Unit\Organization\Membership\Application\HeldMemberships;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(ChooseSignInOrganization::class)]
#[CoversClass(SignInOrganization::class)]
final class ChooseSignInOrganizationTest extends TestCase
{
    private const string OLDEST = FixedTenantContext::ORGANIZATION_ID;

    private const string NEWEST = FixedTenantContext::OTHER_ORGANIZATION_ID;

    /**
     * @param list<HeldMembership> $held
     */
    #[DataProvider('provideWhereASignInOpensCases')]
    public function testWhereASignInOpens(
        array $held,
        ?string $renewing,
        ?string $lastOpened,
        ?SignInOrganization $expected,
    ): void {
        $sessions = new InMemorySessionRepository(...null === $lastOpened ? [] : [
            SessionMother::active(userId: UserMother::DEFAULT_ID, organizationId: $lastOpened),
        ]);
        $choose = new ChooseSignInOrganization(new HeldMemberships(...$held), new OrganizationsLastOpened($sessions));

        $chosen = $choose->choose(UserMother::DEFAULT_ID, $renewing);

        $this->assertSame($expected?->id, $chosen?->id);
        $this->assertSame($expected?->isAGuess, $chosen?->isAGuess);
    }

    /**
     * @return iterable<string, array{list<HeldMembership>, ?string, ?string, ?SignInOrganization}>
     */
    public static function provideWhereASignInOpensCases(): iterable
    {
        $both = [HeldMembershipMother::activeIn(self::OLDEST), HeldMembershipMother::activeIn(self::NEWEST)];
        $newestSuspended = [$both[0], HeldMembershipMother::suspendedIn(self::NEWEST)];

        yield "nobody's member" => [[], null, null, null];
        yield 'the only one' => [[$both[1]], null, null, new SignInOrganization(self::NEWEST, false)];
        yield 'the only one, suspended: the opening refuses them' => [
            [$newestSuspended[1]], null, null, new SignInOrganization(self::NEWEST, false),
        ];
        yield 'the only one open' => [
            $newestSuspended, null, self::NEWEST, new SignInOrganization(self::OLDEST, false),
        ];
        yield 'the one used last' => [$both, null, self::NEWEST, new SignInOrganization(self::NEWEST, false)];
        yield 'the one being renewed, over the one used last' => [
            $both, self::OLDEST, self::NEWEST, new SignInOrganization(self::OLDEST, false),
        ];
        yield 'renewing one they left' => [
            $both, SessionMother::DEFAULT_ORG_ID, self::NEWEST, new SignInOrganization(self::NEWEST, false),
        ];
        yield 'nothing to go by: the oldest, and it is a guess' => [
            $both, null, null, new SignInOrganization(self::OLDEST, true),
        ];
        yield 'the one used last is one they left: a guess again' => [
            $both, null, SessionMother::DEFAULT_ORG_ID, new SignInOrganization(self::OLDEST, true),
        ];
    }
}
