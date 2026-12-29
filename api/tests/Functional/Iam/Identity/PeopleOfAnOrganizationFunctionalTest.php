<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Doctrine\DBAL\Connection;
use Erpify\Iam\Identity\Application\ChangeUserRoles;
use Erpify\Iam\Identity\Application\ChangeUserStatus;
use Erpify\Iam\Identity\Application\FulfilIdentityErasure;
use Erpify\Iam\Identity\Application\OrganizationPeople;
use Erpify\Iam\Identity\Application\Query\SearchUsersQuery;
use Erpify\Iam\Identity\Application\ResetSecondFactor;
use Erpify\Iam\Identity\Application\UnlockUserAccount;
use Erpify\Iam\Identity\Application\UserSearcher;
use Erpify\Iam\Identity\Domain\Enum\PersonStatus;
use Erpify\Iam\Identity\Domain\Exception\UserNotFound;
use Erpify\Iam\Identity\Domain\Projection\UserRow;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine\DoctrineOrganizationPeople;
use Erpify\Iam\Invitation\Application\ResendInvitation;
use Erpify\Iam\Invitation\Application\RevokeInvitation;
use Erpify\Iam\Invitation\Application\SendInvitation;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Search\Domain\SearchCriteria;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\DataFixtures\UserFixtureFactory;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Whom an organization reaches: its members and whoever it has invited and is waiting for. Each is reached by that
 * organization alone.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") every act on an account, over the two contexts it is made of
 */
#[CoversClass(DoctrineOrganizationPeople::class)]
#[CoversClass(SendInvitation::class)]
#[CoversClass(RevokeInvitation::class)]
#[CoversClass(ResendInvitation::class)]
final class PeopleOfAnOrganizationFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;
    use SeatsAnOrganization;

    private const string ADDRESS = 'invited@erpify.test';

    private const string OURS = FixedTenantContext::ORGANIZATION_ID;

    private const string THEIRS = FixedTenantContext::OTHER_ORGANIZATION_ID;

    private Connection $owner;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->owner = OwnerConnection::beside($this->service(Connection::class));
        $this->empty();
        $this->seatOrganization(self::THEIRS);
        $this->enterOrganization(self::OURS);
    }

    protected function tearDown(): void
    {
        $this->empty();
        parent::tearDown();
    }

    #[Test]
    public function whoeverItInvitedIsInItsRegisterUntilTheInvitationEndsAndInNobodyElses(): void
    {
        $shown = $this->invite();
        $this->assertReachedOnlyByUs($shown);

        $this->service(ResendInvitation::class)->resendForInvitedUser($shown);
        $this->assertReachedOnlyByUs($shown);

        $this->service(RevokeInvitation::class)->revokeForInvitedUser($shown);
        $this->assertSame([], $this->register());
        $this->assertNotReached($shown);
        $this->assertNotSame($shown, $this->invite(), 'the address is free at once, and the row is another');
    }

    /** Not that anybody has an account, nor that another organization invited them too. */
    #[Test]
    public function anOrganizationIsToldNothingOfAnAddressThatIsNotItsOwn(): void
    {
        $person = Uuid::generate();
        $user = UserFixtureFactory::create($person, self::ADDRESS, 'a-password');
        $user->pullDomainEvents();
        $this->service(UserRepository::class)->save($user);
        $this->seatMember($person, self::THEIRS);

        $shown = $this->invite();
        $this->assertNotSame($person, $shown);
        $this->assertReachedOnlyByUs($shown);
        $this->assertNotReached($person);

        $this->enterOrganization(self::THEIRS);
        $this->assertSame([$person], $this->register());
        $this->enterOrganization(self::OURS);

        $row = $this->service(UserSearcher::class)->search(
            new SearchUsersQuery(new SearchCriteria(limit: 10, sort: 'email')),
        )->items[0] ?? null;
        $this->assertInstanceOf(UserRow::class, $row);
        $this->assertSame([PersonStatus::INVITED, self::ADDRESS, false], [$row->status, $row->email, $row->hasAvatar]);
    }

    /**
     * There is no account behind the row, so an act on one finds nobody: the answer an unknown id gets.
     */
    #[Test]
    public function anActOnAnAccountFindsNobodyBehindAPendingInvitation(): void
    {
        $shown = $this->invite();
        $acts = [
            'roles' => fn () => $this->service(ChangeUserRoles::class)->run($shown, Role::VIEWER),
            'suspend' => fn () => $this->service(ChangeUserStatus::class)->suspend($shown),
            'reinstate' => fn () => $this->service(ChangeUserStatus::class)->reinstate($shown),
            'deactivate' => fn () => $this->service(ChangeUserStatus::class)->deactivate($shown),
            'unlock' => fn () => $this->service(UnlockUserAccount::class)->run($shown),
            'reset' => fn () => $this->service(ResetSecondFactor::class)->run($shown),
        ];

        foreach ($acts as $act => $run) {
            try {
                $run();
                $this->fail($act . ' found somebody');
            } catch (UserNotFound) {
                $this->assertReachedOnlyByUs($shown);
            }
        }

        $this->service(FulfilIdentityErasure::class)->execute($shown);
        $this->assertSame([], $this->register(), 'the erasure ends the invitation, which is all there is of them');
    }

    /** @return string the id the register shows for the pending invitation */
    private function invite(): string
    {
        $this->service(SendInvitation::class)->invite(self::ADDRESS, Role::EDITOR);
        $id = $this->owner->fetchOne(
            "SELECT invited_user_id FROM iam_invitation WHERE address = ? AND status = 'SENT'",
            [self::ADDRESS],
        );
        $this->assertIsString($id);

        return $id;
    }

    private function assertReachedOnlyByUs(string $person): void
    {
        $this->enterOrganization(self::OURS);
        $this->assertSame([$person], $this->register());
        $this->service(OrganizationPeople::class)->ensureIncludes($person);

        $this->enterOrganization(self::THEIRS);
        $this->assertNotContains($person, $this->register());
        $this->assertNotReached($person);
        $this->enterOrganization(self::OURS);
    }

    private function assertNotReached(string $person): void
    {
        try {
            $this->service(OrganizationPeople::class)->ensureIncludes($person);
            $this->fail('An organization reached somebody who is not its own.');
        } catch (UserNotFound) {
            $this->addToAssertionCount(1);
        }
    }

    /** @return list<string> whoever the register of the organization in context lists */
    private function register(): array
    {
        $page = $this->service(UserSearcher::class)->search(
            new SearchUsersQuery(new SearchCriteria(limit: 10, sort: 'email')),
        );

        return \array_map(static fn (UserRow $row): string => $row->id, $page->items);
    }

    private function empty(): void
    {
        $this->owner->executeStatement(
            'TRUNCATE iam_invitation, iam_session, membership, organization, identity_user, event_store, audit_log '
            . 'CASCADE',
        );
    }
}
