<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Application\AddressErasureResult;
use Erpify\Iam\Identity\Application\EraseSubjectByAddress;
use Erpify\Iam\Identity\Application\EraseSubjectInvitations;
use Erpify\Iam\Identity\Domain\Email;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Iam\Identity\Infrastructure\Cli\EraseIdentitySubjectCommand;
use Erpify\Iam\Invitation\Application\PurgeUserInvitations;
use Erpify\Iam\Invitation\Application\SendInvitation;
use Erpify\Iam\Invitation\Infrastructure\Persistence\Doctrine\DoctrineInvitationRepository;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Persistence\Application\TransactionManager;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\DataFixtures\UserFixtureFactory;
use Erpify\Tests\Double\Tenancy\FixedTenantContext;
use Erpify\Tests\Functional\Iam\RunsARivalProcess;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * Two organizations have invited one address. The operator, who acts for the person, ends both invitations however the
 * person is named to them; an administrator ends their own.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the console over the real stores of two contexts
 */
#[CoversClass(EraseIdentitySubjectCommand::class)]
#[CoversClass(EraseSubjectByAddress::class)]
#[CoversClass(EraseSubjectInvitations::class)]
#[CoversClass(AddressErasureResult::class)]
#[CoversClass(PurgeUserInvitations::class)]
#[CoversClass(DoctrineInvitationRepository::class)]
final class EraseSubjectByAddressFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;
    use RunsARivalProcess;
    use SeatsAnOrganization;

    private const string ADDRESS = 'invited-twice@erpify.test';

    private const string OURS = FixedTenantContext::ORGANIZATION_ID;

    private const string THEIRS = FixedTenantContext::OTHER_ORGANIZATION_ID;

    private Connection $owner;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->owner = OwnerConnection::beside($this->service(Connection::class));
        $this->empty();
        $this->seatOrganization();
        $this->seatOrganization(self::THEIRS);
    }

    protected function tearDown(): void
    {
        $this->empty();
        parent::tearDown();
    }

    #[Test]
    public function byTheAddressWithNoAccount(): void
    {
        $this->inviteFromBoth();

        $this->assertSame(Command::SUCCESS, $this->eraseByAddress());

        $this->assertSame([], $this->organizationsWithOnePending());
        $this->assertSame(
            [['GDPR_ERASURE_EXECUTED', 'system', null, null, null, '{"invitations_deleted": 2}']],
            $this->evidence(),
        );
    }

    /** And there is nothing to be evidence of. */
    #[Test]
    public function byAnAddressNobodyKnows(): void
    {
        $this->assertSame(Command::SUCCESS, $this->eraseByAddress());

        $this->assertSame([], $this->evidence());
    }

    #[Test]
    public function byTheIdOfOneOfThePendingRows(): void
    {
        $this->inviteFromBoth();
        $shownBy = $this->owner->fetchOne(
            'SELECT invited_user_id FROM iam_invitation WHERE organization_id = ?',
            [self::THEIRS],
        );
        $this->assertIsString($shownBy);

        $this->assertSame(Command::SUCCESS, $this->command()->execute(['user-id' => $shownBy, '--force' => true]));

        $this->assertSame([], $this->organizationsWithOnePending());
    }

    /** The administrator's leaves the other organization's, and the person has no id any more to reach it by. */
    #[Test]
    public function afterAnAdministratorErasedTheAccount(): void
    {
        $administrator = $this->account('the-administrator@erpify.test', Role::ADMIN);
        $person = $this->account(self::ADDRESS, Role::VIEWER);
        $this->inviteFrom(self::THEIRS);

        $erasure = $this->rival('erase', self::OURS, $person, $administrator);
        $this->assertSame('done', $this->outcomeOf($erasure));
        $this->assertSame([self::THEIRS], $this->organizationsWithOnePending());
        // The other process erased the person this one still has in memory.
        $this->service(EntityManagerInterface::class)->clear();

        $this->assertSame(Command::SUCCESS, $this->command()->execute(['user-id' => $person, '--force' => true]));
        $this->assertSame([self::THEIRS], $this->organizationsWithOnePending(), 'the id shows nothing');

        $this->assertSame(Command::SUCCESS, $this->eraseByAddress());
        $this->assertSame([], $this->organizationsWithOnePending());
    }

    #[Test]
    public function byTheAddressOfAnAccount(): void
    {
        $person = $this->account(self::ADDRESS, Role::VIEWER);
        $this->inviteFrom(self::THEIRS);

        $this->assertSame(Command::SUCCESS, $this->eraseByAddress());

        $this->assertSame([], $this->organizationsWithOnePending());
        $this->assertSame([], $this->owner->fetchFirstColumn('SELECT id FROM identity_user WHERE id = ?', [$person]));
        $this->assertSame([], $this->owner->fetchFirstColumn('SELECT id FROM membership'));
    }

    /** Or an invitation sent, or accepted, between the question and the deletion would outlive the erasure. */
    #[Test]
    public function holdsTheAddressUntilItIsDone(): void
    {
        $this->service(TransactionManager::class)->transactional(function (): void {
            $this->assertSame(0, $this->addressesHeld());

            $this->service(EraseSubjectByAddress::class)->execute(Email::from(self::ADDRESS));

            $this->assertSame(1, $this->addressesHeld());
        });
    }

    /** @return list<list<mixed>> */
    private function evidence(): array
    {
        return $this->owner->fetchAllNumeric(
            'SELECT action, actor_type, resource_id, organization_id, correlation_id, metadata::text FROM audit_log '
            . "WHERE action LIKE 'GDPR_%'",
        );
    }

    private function addressesHeld(): mixed
    {
        return $this->owner->fetchOne(
            "SELECT COUNT(*) FROM pg_locks WHERE locktype = 'advisory' AND granted "
            . 'AND database = (SELECT oid FROM pg_database WHERE datname = current_database())',
        );
    }

    private function eraseByAddress(): int
    {
        $command = $this->command();
        $command->setInputs([self::ADDRESS]);

        return $command->execute(['--by-address' => true, '--force' => true]);
    }

    private function command(): CommandTester
    {
        $this->service(ScopedTenantContext::class)->reset();
        $kernel = self::$kernel;
        $this->assertInstanceOf(KernelInterface::class, $kernel);

        return new CommandTester((new Application($kernel))->find('identity:gdpr:erase-subject'));
    }

    private function inviteFromBoth(): void
    {
        $this->inviteFrom(self::OURS);
        $this->inviteFrom(self::THEIRS);
        $this->assertSame([self::OURS, self::THEIRS], $this->organizationsWithOnePending());
    }

    private function inviteFrom(string $organizationId): void
    {
        $this->enterOrganization($organizationId);
        $this->service(SendInvitation::class)->invite(self::ADDRESS, Role::EDITOR);
    }

    /** @return list<mixed> */
    private function organizationsWithOnePending(): array
    {
        return $this->owner->fetchFirstColumn(
            "SELECT organization_id FROM iam_invitation WHERE status = 'SENT' ORDER BY organization_id",
        );
    }

    private function account(string $address, Role $role): string
    {
        $id = Uuid::generate();
        $user = UserFixtureFactory::create($id, $address, 'a-password');
        $user->pullDomainEvents();
        $this->service(UserRepository::class)->save($user);
        $this->seatMember($id, self::OURS, [$role->value]);

        return $id;
    }

    private function empty(): void
    {
        $this->owner->executeStatement(
            'TRUNCATE iam_invitation, iam_session, membership, organization, identity_user, event_store, audit_log '
            . 'CASCADE',
        );
    }
}
