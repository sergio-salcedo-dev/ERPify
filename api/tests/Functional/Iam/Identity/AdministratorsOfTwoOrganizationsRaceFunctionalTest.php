<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Closure;
use Doctrine\DBAL\Connection;
use Erpify\Iam\Identity\Application\ChangeUserRoles;
use Erpify\Iam\Identity\Application\ChangeUserStatus;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Identity\Domain\Repository\ActiveAdministratorDirectory;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine\DoctrineActiveAdministratorDirectory;
use Erpify\Iam\Invitation\Application\SendInvitation;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\Iam\RunsARivalProcess;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Process\Process;

/**
 * Two organizations, each with two administrators, whose suspensions run at the same time: an organization is never
 * left with nobody able to administer it, whoever administers the other, and neither one waits for the other's.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(DoctrineActiveAdministratorDirectory::class)]
final class AdministratorsOfTwoOrganizationsRaceFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;
    use RunsARivalProcess;
    use SeatsAnOrganization;

    private Connection $connection;

    /** @var array{string, string} */
    private array $mine;

    /** @var array{string, string} those of the other organization */
    private array $theirs;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = $this->service(Connection::class);
        $this->empty();

        $mine = FixedTenantContext::ORGANIZATION_ID;
        $this->mine = [$this->administratorOf($mine), $this->administratorOf($mine)];
        $other = FixedTenantContext::OTHER_ORGANIZATION_ID;
        $this->theirs = [$this->administratorOf($other), $this->administratorOf($other)];
        $this->enterOrganization();
    }

    protected function tearDown(): void
    {
        $this->empty();
        parent::tearDown();
    }

    /**
     * Whichever goes first and however it takes an administrator away, the other one waits and is then judged by what
     * the first left.
     *
     * @param Closure(self, string): void $first
     */
    #[Test]
    #[DataProvider('provideTheLastTwoOfOneOrganizationAreNotBothTakenAwayWhileAnotherKeepsItsOwnCases')]
    public function theLastTwoOfOneOrganizationAreNotBothTakenAwayWhileAnotherKeepsItsOwn(
        Closure $first,
        string $second,
        bool $reversed,
    ): void {
        [$goesFirst, $stays] = $reversed ? \array_reverse($this->mine) : $this->mine;

        $rival = $this->service(TransactionManager::class)->transactional(
            function () use ($first, $second, $goesFirst, $stays): Process {
                $first($this, $goesFirst);
                $rival = $this->rival($second, FixedTenantContext::ORGANIZATION_ID, $stays);
                $this->untilItWaitsFor($this->connection, $rival);

                return $rival;
            },
        );

        $this->assertSame('last-active-administrator-protected', $this->outcomeOf($rival));
        $this->assertSame([$stays, ...$this->theirs], $this->activeAdministrators());
    }

    /**
     * @return iterable<string, array{Closure(self, string): void, string, bool}>
     */
    public static function provideTheLastTwoOfOneOrganizationAreNotBothTakenAwayWhileAnotherKeepsItsOwnCases(): iterable
    {
        $suspension = static fn (self $test, string $userId) => $test->service(ChangeUserStatus::class)
            ->suspend($userId)
        ;
        $demotion = static fn (self $test, string $userId) => $test->service(ChangeUserRoles::class)
            ->run($userId, Role::EDITOR)
        ;

        yield 'two suspensions' => [$suspension, 'suspend', false];
        yield 'two suspensions, the other way round' => [$suspension, 'suspend', true];
        yield 'two demotions' => [$demotion, 'demote', false];
        yield 'two demotions, the other way round' => [$demotion, 'demote', true];
        yield 'a suspension after a demotion' => [$demotion, 'suspend', false];
        yield 'a demotion after a suspension' => [$suspension, 'demote', false];
    }

    /**
     * The request of the second administrator was admitted while they still were one. Whatever it hands out or takes
     * away, it waits for the demotion and is then refused.
     */
    #[Test]
    #[DataProvider('provideWhoLosesTheRoleMeanwhileChangesNobodyCases')]
    public function whoLosesTheRoleMeanwhileChangesNobody(string $act, string $statusOfTheSubject): void
    {
        [, $demoted] = $this->mine;
        $organizationId = FixedTenantContext::ORGANIZATION_ID;
        $subject = $this->memberOf($organizationId, Role::VIEWER, $statusOfTheSubject);

        $rival = $this->service(TransactionManager::class)->transactional(
            function () use ($act, $demoted, $organizationId, $subject): Process {
                $this->service(ChangeUserRoles::class)->run($demoted, Role::EDITOR);
                $rival = $this->rival(
                    $act,
                    $organizationId,
                    'invite-administrator' === $act ? 'invited-meanwhile@erpify.test' : $subject,
                    $demoted,
                );
                $this->untilItWaitsFor($this->connection, $rival);

                return $rival;
            },
        );

        $this->assertSame('administration-no-longer-held', $this->outcomeOf($rival));
        $this->assertSame(
            ['ACTIVE ' . $statusOfTheSubject . ' ["VIEWER"]'],
            OwnerConnection::beside($this->connection)->fetchFirstColumn(
                "SELECT concat_ws(' ', u.status, m.status, m.roles) FROM membership m "
                . 'JOIN identity_user u ON u.id = m.user_id WHERE m.user_id = ?',
                [$subject],
            ),
        );
        $this->assertSame(
            [],
            OwnerConnection::beside($this->connection)->fetchFirstColumn('SELECT id FROM iam_invitation'),
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideWhoLosesTheRoleMeanwhileChangesNobodyCases(): iterable
    {
        yield 'promote' => ['promote', 'ACTIVE'];
        yield 'suspend' => ['suspend', 'ACTIVE'];
        yield 'reinstate' => ['reinstate', 'SUSPENDED'];
        yield 'remove' => ['remove', 'ACTIVE'];
        yield 'erase' => ['erase', 'ACTIVE'];
        yield 'unlock' => ['unlock', 'ACTIVE'];
        yield 'reset the second factor' => ['reset-second-factor', 'ACTIVE'];
        yield 'invite an administrator' => ['invite-administrator', 'ACTIVE'];
    }

    /**
     * The row each one locks is its own. The transaction here takes that lock and nothing more: two that both publish
     * an event also meet on the checkpoint of a projection, which is one row for every organization.
     */
    #[Test]
    public function theAdministratorsOfOneOrganizationAreNotLockedForAnother(): void
    {
        [$theirs, $theirsLeft] = $this->theirs;

        $outcome = $this->service(TransactionManager::class)->transactional(function () use ($theirs): string {
            $this->service(ActiveAdministratorDirectory::class)->lockAdministration();

            // It ends while this transaction still holds its own organization, or the wait runs out of time.
            return $this->outcomeOf($this->rival('suspend', FixedTenantContext::OTHER_ORGANIZATION_ID, $theirs));
        });

        $this->assertSame('done', $outcome);
        $this->assertSame(
            [...$this->mine, $theirsLeft],
            $this->activeMembers(),
        );
    }

    /**
     * A membership names its organization by a foreign key, and writing one takes a share of that organization's row.
     * The lock leaves the share free, so nobody waits to join while administration changes hands.
     */
    #[Test]
    public function somebodyJoinsTheOrganizationWhileItsAdministrationIsHeld(): void
    {
        $token = $this->service(SendInvitation::class)
            ->invite('joins-meanwhile@erpify.test', Role::EDITOR)
            ->acceptToken
        ;

        $outcome = $this->service(TransactionManager::class)->transactional(function () use ($token): string {
            $this->service(ActiveAdministratorDirectory::class)->lockAdministration();

            return $this->outcomeOf($this->rival('accept', FixedTenantContext::ORGANIZATION_ID, $token));
        });

        $this->assertSame('done', $outcome);
        $this->assertCount(5, $this->activeMembers());
    }

    /**
     * @return list<mixed> in the order they were created
     */
    private function activeMembers(): array
    {
        return OwnerConnection::beside($this->connection)
            ->fetchFirstColumn("SELECT user_id FROM membership WHERE status = 'ACTIVE' ORDER BY user_id")
        ;
    }

    /**
     * @return list<mixed> in the order they were created
     */
    private function activeAdministrators(): array
    {
        return OwnerConnection::beside($this->connection)->fetchFirstColumn(
            "SELECT user_id FROM membership WHERE status = 'ACTIVE' AND CAST(roles AS jsonb) @> '[\"ADMIN\"]' "
            . 'ORDER BY user_id',
        );
    }

    private function administratorOf(string $organizationId): string
    {
        return $this->memberOf($organizationId, Role::ADMIN);
    }

    private function memberOf(string $organizationId, Role $role, string $status = 'ACTIVE'): string
    {
        $userId = Uuid::generate();
        $user = User::register(
            $userId,
            $userId . '@erpify.test',
            HashedPassword::fromHash('hashed-password-placeholder'),
        );
        $user->pullDomainEvents();
        $this->service(UserRepository::class)->save($user);
        $this->seatMember($userId, $organizationId, [$role->value], $status);

        return $userId;
    }

    private function empty(): void
    {
        OwnerConnection::beside($this->connection)->executeStatement(
            'TRUNCATE iam_invitation, iam_session, membership, organization, identity_user, event_store, audit_log '
            . 'CASCADE',
        );
    }
}
