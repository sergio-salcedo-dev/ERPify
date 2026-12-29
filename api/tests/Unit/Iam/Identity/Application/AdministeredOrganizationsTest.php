<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Erpify\Iam\Identity\Application\AdministeredOrganizations;
use Erpify\Iam\Identity\Domain\Exception\LastActiveAdministratorProtected;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Audit\Domain\ActorContext;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Double\Tenancy\RecordingOrganizationScope;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use Erpify\Tests\Unit\Organization\Membership\Application\InMemoryMembershipRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[CoversClass(AdministeredOrganizations::class)]
#[CoversClass(LastActiveAdministratorProtected::class)]
final class AdministeredOrganizationsTest extends TestCase
{
    private const string FIRST = FixedTenantContext::ORGANIZATION_ID;

    private const string SECOND = FixedTenantContext::OTHER_ORGANIZATION_ID;

    private InMemoryMembershipRepository $memberships;

    private RecordingOrganizationScope $scope;

    protected function setUp(): void
    {
        parent::setUp();
        $this->memberships = new InMemoryMembershipRepository();
        $this->scope = new RecordingOrganizationScope();
    }

    public function testTheOperatorHoldsEveryOrganizationThePersonAdministersInAscendingOrder(): void
    {
        $this->memberships->join(UserMother::DEFAULT_ID, self::SECOND, Role::ADMIN);
        $this->memberships->join(UserMother::DEFAULT_ID, self::FIRST, Role::ADMIN);
        $this->memberships->join(UserMother::DEFAULT_ID, '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a77', Role::EDITOR);

        $directory = new InMemoryActiveAdministratorDirectory([]);

        $held = AdministrationHolds::by(ActorContext::system(), $directory, $this->memberships, $this->scope)
            ->hold(UserMother::DEFAULT_ID)
        ;

        $this->assertSame([self::FIRST, self::SECOND], $held);
        $this->assertSame($held, $this->scope->entered);
        $this->assertSame(2, $directory->setLocksTaken);
    }

    public function testTheRefusalNamesTheOrganizationsToTheOperatorAndKeepsThemOutOfItsContext(): void
    {
        $this->memberships->join(UserMother::DEFAULT_ID, self::FIRST, Role::ADMIN);
        $this->memberships->join(UserMother::DEFAULT_ID, self::SECOND, Role::ADMIN);

        try {
            $this->survival([UserMother::DEFAULT_ID => true], [self::FIRST, self::SECOND]);
            $this->fail('Two organizations were left with no administrator.');
        } catch (LastActiveAdministratorProtected $refusal) {
            $this->assertSame([self::FIRST, self::SECOND], $refusal->organizationIds());
            $this->assertSame(['userId' => UserMother::DEFAULT_ID], $refusal->context());
        }
    }

    public function testAnOrganizationTheyCameToAdministerMeanwhileWasNotHeldAndCounts(): void
    {
        $this->memberships->join(UserMother::DEFAULT_ID, self::FIRST, Role::ADMIN);
        $this->memberships->join(UserMother::DEFAULT_ID, self::SECOND, Role::ADMIN);
        $another = [UserMother::DEFAULT_ID => true, '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a88' => true];

        try {
            $this->survival($another, [self::FIRST]);
            $this->fail('An organization nobody held was judged.');
        } catch (LastActiveAdministratorProtected $refusal) {
            $this->assertSame([self::SECOND], $refusal->organizationIds());
        }
    }

    public function testWhoeverAdministersNothingIsHeldByNothing(): void
    {
        $this->memberships->join(UserMother::DEFAULT_ID, self::FIRST, Role::EDITOR);

        $this->survival([], []);

        $this->assertSame([], $this->scope->entered);
    }

    /** An administrator acts for the organization in context and is told of no other. */
    public function testAnAdministratorHoldsTheirOwnOrganizationAlone(): void
    {
        $directory = new InMemoryActiveAdministratorDirectory([UserMother::DEFAULT_ID => true]);
        $administrator = AdministrationHolds::by(
            ActorContext::forUser(UserMother::DEFAULT_ID),
            $directory,
            $this->memberships,
            $this->scope,
        );

        $this->assertSame([], $administrator->hold(UserMother::DEFAULT_ID));
        $this->assertSame(1, $directory->setLocksTaken);

        try {
            $administrator->ensureSurvive(UserMother::DEFAULT_ID, []);
            $this->fail('The last administrator was let go.');
        } catch (LastActiveAdministratorProtected $refusal) {
            $this->assertSame([], $refusal->organizationIds());
            $this->assertSame([], $this->scope->entered);
        }
    }

    /**
     * @param array<string, bool> $administrators
     * @param list<string>        $held
     */
    private function survival(array $administrators, array $held): void
    {
        AdministrationHolds::by(
            ActorContext::system(),
            new InMemoryActiveAdministratorDirectory($administrators),
            $this->memberships,
            $this->scope,
        )->ensureSurvive(UserMother::DEFAULT_ID, $held);
    }
}
