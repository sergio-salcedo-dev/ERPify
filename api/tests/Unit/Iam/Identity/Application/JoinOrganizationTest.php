<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Identity\Application;

use Closure;
use Erpify\Iam\Identity\Application\JoinOrganization;
use Erpify\Iam\Identity\Domain\Email;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\Enum\IdentityStatus;
use Erpify\Iam\Identity\Domain\Exception\AccountDeactivated;
use Erpify\Iam\Identity\Domain\Exception\InvalidCurrentPassword;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Organization\Membership\Application\GrantMembership;
use Erpify\Organization\Membership\Domain\Exception\UserAlreadyMember;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Audit\Domain\AuditLevel;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Unit\Iam\Identity\Domain\Entity\Mother\UserMother;
use Erpify\Tests\Unit\Organization\Membership\Application\InMemoryMembershipRepository;
use Erpify\Tests\Unit\Organization\Organization\Application\InMemoryOrganizationRepository;
use Erpify\Tests\Unit\Shared\Audit\Infrastructure\Double\RecordingAuditLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(JoinOrganization::class)]
final class JoinOrganizationTest extends TestCase
{
    private const string INVITATION_ID = '0190b1c2-d3e4-7f5a-8b6c-1d2e3f4a5b60';

    private const string NEW_ID = '0190b1c2-d3e4-7f5a-8b6c-1d2e3f4a5b61';

    private InMemoryMembershipRepository $memberships;

    private RecordingAuditLogger $audit;

    protected function setUp(): void
    {
        parent::setUp();
        $this->memberships = new InMemoryMembershipRepository();
        $this->audit = new RecordingAuditLogger();
    }

    public function testTheTrailOfWhoeverJoinsNamesThemAndCarriesTheInvitation(): void
    {
        $this->assertSame(self::NEW_ID, $this->asNewcomer(new InMemoryUserRepository(), Role::EDITOR));

        $this->assertSame(['USER_JOINED', 'USER_ROLES_GRANTED'], \array_column($this->audit->records, 'action'));

        foreach ($this->audit->records as $record) {
            $this->assertSame(AuditLevel::SECURITY, $record['level']);
            $this->assertSame('User', $record['resource']?->type);
            $this->assertSame(self::NEW_ID, $record['resource']->id);
        }

        $this->assertSame(['invitation_id' => self::INVITATION_ID], $this->audit->records[0]['metadata'] ?? null);
        $this->assertSame(
            ['previous_roles' => [], 'new_roles' => ['EDITOR']],
            $this->audit->records[1]['metadata'] ?? null,
        );
    }

    #[DataProvider('provideWhoIsAnAccountCases')]
    public function testWhoIsAnAccount(User $user, bool $isAnAccount): void
    {
        $join = $this->join(new InMemoryUserRepository($user));

        $this->assertSame($isAnAccount ? UserMother::DEFAULT_ID : null, $join->accountOf($this->address()));
    }

    /**
     * @return iterable<string, array{User, bool}>
     */
    public static function provideWhoIsAnAccountCases(): iterable
    {
        yield 'with a password' => [UserMother::create(), true];
        yield 'waiting for one' => [UserMother::invited(), false];
        yield 'withdrawn before setting one' => [UserMother::revoked(), false];
    }

    public function testNobodyIsNoAccountAndADeactivatedOneIsRefused(): void
    {
        $this->assertNull($this->join(new InMemoryUserRepository())->accountOf($this->address()));

        $deactivated = UserMother::create();
        $deactivated->deactivate();
        $users = new InMemoryUserRepository($deactivated);

        $acts = [
            fn (): ?string => $this->join($users)->accountOf($this->address()),
            fn (): ?string => $this->asNewcomer($users),
            fn (): string => $this->asAccount($users),
        ];

        foreach ($acts as $act) {
            try {
                $act();
                $this->fail('a deactivated account joined');
            } catch (AccountDeactivated) {
                $this->assertNothingHappened($users);
            }
        }
    }

    public function testAnAccountIsNoNewcomerAndKeepsItsPassword(): void
    {
        $user = UserMother::create();
        $users = new InMemoryUserRepository($user);

        $this->assertNull($this->asNewcomer($users));

        $this->assertSame(UserMother::DEFAULT_HASH, $user->passwordHash()?->toString());
        $this->assertNothingHappened($users);
    }

    /** Erased and created again meanwhile, or never an account: what was proven was somebody else's password. */
    public function testTheAccountThatJoinsIsTheOneThatWasProven(): void
    {
        foreach ([null, UserMother::invited(), UserMother::create(self::NEW_ID)] as $holder) {
            $users = $holder instanceof User ? new InMemoryUserRepository($holder) : new InMemoryUserRepository();

            try {
                $this->asAccount($users);
                $this->fail('somebody else joined');
            } catch (InvalidCurrentPassword) {
                $this->assertNothingHappened($users);
            }
        }
    }

    public function testNothingOfTheAccountIsWritten(): void
    {
        $user = UserMother::create();
        $users = new InMemoryUserRepository($user);

        $this->assertSame(UserMother::DEFAULT_ID, $this->asAccount($users, Role::VIEWER));

        $this->assertSame([], $users->saved);
        $this->assertSame(IdentityStatus::ACTIVE, $user->status());
        $this->assertSame([], $user->pullDomainEvents());
        $this->assertCount(1, $this->memberships->saved);
    }

    public function testWhoeverIsAMemberAlreadyIsRefusedAndKeepsTheirRoles(): void
    {
        $this->memberships->join(UserMother::DEFAULT_ID, FixedTenantContext::ORGANIZATION_ID, Role::ADMIN);

        try {
            $this->asAccount(new InMemoryUserRepository(UserMother::create()), Role::VIEWER);
            $this->fail('Expected UserAlreadyMember.');
        } catch (UserAlreadyMember) {
            $this->assertCount(1, $this->memberships->saved);
            $this->assertSame([Role::ADMIN], $this->memberships->saved[0]->standing()->roles);
            $this->assertSame([], $this->audit->records);
        }
    }

    private function assertNothingHappened(InMemoryUserRepository $users): void
    {
        $this->assertSame([], $users->saved);
        $this->assertSame([], $this->memberships->saved);
        $this->assertSame([], $this->audit->records);
    }

    private function asNewcomer(InMemoryUserRepository $users, Role ...$roles): ?string
    {
        return $this->join($users)->asNewcomer(
            $this->address(),
            self::NEW_ID,
            $this->password(),
            self::INVITATION_ID,
            ...$roles,
        );
    }

    private function asAccount(InMemoryUserRepository $users, Role ...$roles): string
    {
        return $this->join($users)->asAccount(
            $this->address(),
            UserMother::DEFAULT_ID,
            self::INVITATION_ID,
            ...$roles,
        );
    }

    private function join(InMemoryUserRepository $users): JoinOrganization
    {
        return new JoinOrganization(
            $users,
            new GrantMembership($this->memberships, new InMemoryOrganizationRepository()),
            $this->audit,
            new InlineTransactionManager(),
            new FixedTenantContext(),
        );
    }

    private function address(): Email
    {
        return Email::from(UserMother::DEFAULT_EMAIL);
    }

    /**
     * @return Closure(): HashedPassword
     */
    private function password(): Closure
    {
        return static fn (): HashedPassword => HashedPassword::fromHash('the-chosen-hash');
    }
}
