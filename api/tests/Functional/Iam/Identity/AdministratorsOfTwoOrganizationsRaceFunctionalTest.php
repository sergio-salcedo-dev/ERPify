<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Doctrine\DBAL\Connection;
use Erpify\Iam\Identity\Application\ChangeUserStatus;
use Erpify\Iam\Identity\Domain\Entity\User;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Identity\Domain\Repository\ActiveAdministratorDirectory;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine\DoctrineActiveAdministratorDirectory;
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
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Process\Process;

/**
 * Two organizations, each with two administrators, whose suspensions run at the same time: an organization is never
 * left with nobody able to administer it, whoever administers the other, and neither one waits for the other's.
 *
 * @internal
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

    #[Test]
    public function theLastTwoOfOneOrganizationAreNotBothSuspendedWhileAnotherKeepsItsOwn(): void
    {
        [$first, $second] = $this->mine;

        $rival = $this->service(TransactionManager::class)->transactional(function () use ($first, $second): Process {
            $this->service(ChangeUserStatus::class)->suspend($first);
            $rival = $this->rival('suspend', FixedTenantContext::ORGANIZATION_ID, $second);
            $this->untilItWaitsFor($this->connection, $rival);

            return $rival;
        });

        $this->assertSame('last-active-administrator-protected', $this->outcomeOf($rival));
        $this->assertSame(
            [$second, ...$this->theirs],
            $this->activeMembers(),
        );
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
     * A membership names its organization by a foreign key, and writing one takes a share of that organization's row. The
     * lock leaves the share free, so nobody waits to join while administration changes hands.
     */
    #[Test]
    public function somebodyJoinsTheOrganizationWhileItsAdministrationIsHeld(): void
    {
        $outcome = $this->service(TransactionManager::class)->transactional(function (): string {
            $this->service(ActiveAdministratorDirectory::class)->lockAdministration();

            return $this->outcomeOf(
                $this->rival('invite', FixedTenantContext::ORGANIZATION_ID, 'joins-meanwhile@erpify.test'),
            );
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

    private function administratorOf(string $organizationId): string
    {
        $userId = Uuid::generate();
        $user = User::register(
            $userId,
            $userId . '@erpify.test',
            HashedPassword::fromHash('hashed-password-placeholder'),
        );
        $user->pullDomainEvents();
        $this->service(UserRepository::class)->save($user);
        $this->seatMember($userId, $organizationId, [Role::ADMIN->value]);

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
