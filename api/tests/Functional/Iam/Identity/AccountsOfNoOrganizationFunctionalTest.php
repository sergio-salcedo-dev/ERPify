<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Application\AccountsOfNoOrganization;
use Erpify\Iam\Identity\Application\GiveAccountToOrganization;
use Erpify\Iam\Identity\Domain\Enum\IdentityStatus;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Iam\Identity\Infrastructure\Cli\GrantMissingMembershipCommand;
use Erpify\Iam\Identity\Infrastructure\Cli\ListAccountsOfNoOrganizationCommand;
use Erpify\Iam\Identity\Infrastructure\Persistence\Doctrine\DbalAccountsOfNoOrganization;
use Erpify\Iam\Invitation\Application\RevokeInvitation;
use Erpify\Iam\Invitation\Application\SendInvitation;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\DataFixtures\UserFixtureFactory;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\ErrorHandler\BufferingLogger;

/**
 * An account without a membership is reported and given to nobody until an operator names an organization, by the
 * migration that hides it from every administrator and by the two commands that repair it.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(ListAccountsOfNoOrganizationCommand::class)]
#[CoversClass(GrantMissingMembershipCommand::class)]
#[CoversClass(GiveAccountToOrganization::class)]
#[CoversClass(DbalAccountsOfNoOrganization::class)]
final class AccountsOfNoOrganizationFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;
    use SeatsAnOrganization;

    private const string ORGANIZATION = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4b01';

    private const string ANOTHER = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4b02';

    private Connection $owner;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->owner = OwnerConnection::beside($this->service(Connection::class));
        $this->empty();
        $this->seatOrganization(self::ORGANIZATION);
        $this->seatOrganization(self::ANOTHER);
        $this->service(ScopedTenantContext::class)->reset();
    }

    protected function tearDown(): void
    {
        $this->empty();
        parent::tearDown();
    }

    #[Test]
    #[DataProvider('provideAnAccountNoOrganizationHasIsListedCases')]
    public function anAccountNoOrganizationHasIsListed(string $status): void
    {
        $this->seatMember($this->account(), self::ORGANIZATION);
        $this->seatMember($this->account(), self::ANOTHER);
        $lost = $this->account($status);

        $this->assertSame(
            [$lost => IdentityStatus::from($status)],
            $this->service(AccountsOfNoOrganization::class)->all(),
        );

        $console = $this->console();
        $exit = $console->run(['command' => 'identity:membership:missing']);

        $this->assertSame(Command::FAILURE, $exit, $console->getDisplay());
        $this->assertStringContainsString($lost, $console->getDisplay());
        $this->assertStringNotContainsString('@erpify.test', $console->getDisplay());
    }

    /** @return iterable<string, array{string}> */
    public static function provideAnAccountNoOrganizationHasIsListedCases(): iterable
    {
        yield 'active' => ['ACTIVE'];
        yield 'invited, by a version that created it then' => ['INVITED'];
        yield 'deactivated' => ['DEACTIVATED'];
        yield 'withdrawn' => ['REVOKED'];
    }

    /** Nothing is to be decided about whoever has still to answer, and it is again once the invitation ends. */
    #[Test]
    public function oneWhoseAddressHasAPendingInvitationIsNotListedUntilItEnds(): void
    {
        $waiting = $this->account('INVITED');
        $this->enterOrganization(self::ANOTHER);
        $invitation = $this->service(SendInvitation::class)->invite($waiting . '@erpify.test', Role::VIEWER);

        $this->assertSame([], $this->service(AccountsOfNoOrganization::class)->all());
        $this->assertSame(Command::SUCCESS, $this->console()->run(['command' => 'identity:membership:missing']));

        $this->enterOrganization(self::ANOTHER);
        $this->service(RevokeInvitation::class)->revoke(\explode('.', $invitation->acceptToken)[0]);
        $this->assertSame([$waiting], \array_keys($this->service(AccountsOfNoOrganization::class)->all()));
    }

    #[Test]
    public function theOperatorGivesItToTheOrganizationNamedAndToNoOther(): void
    {
        $lost = $this->account();

        $this->assertSame(Command::SUCCESS, $this->grant($lost, self::ANOTHER));
        $this->assertSame([[$lost, self::ANOTHER]], $this->memberships());
        $this->assertSame([[$lost, self::ANOTHER]], $this->grantsInTheTrail());
        $this->assertSame(
            [['["VIEWER"]', 'ACTIVE']],
            $this->owner->fetchAllNumeric('SELECT roles::text, status FROM membership'),
        );

        $this->assertSame(Command::FAILURE, $this->grant($lost, self::ORGANIZATION), 'a member was given away');
        $this->assertSame([[$lost, self::ANOTHER]], $this->memberships());
        $this->assertSame([[$lost, self::ANOTHER]], $this->grantsInTheTrail(), 'a refusal said it had granted');
    }

    #[Test]
    public function itIsGivenToNobodyWhileTheOrganizationIsNotNamed(): void
    {
        $lost = $this->account();
        $this->owner->executeStatement('DELETE FROM organization WHERE id = ?', [self::ANOTHER]);

        $this->assertSame(Command::INVALID, $this->grant($lost, null), 'the only organization was assumed');
        $this->assertSame(Command::INVALID, $this->grant($lost, self::ORGANIZATION, []), 'no role was named');
        $this->assertSame(
            Command::INVALID,
            $this->grant($lost, self::ORGANIZATION, ['VIEWER', 'VIEWR']),
            'a mistyped role granted the other one',
        );
        $this->assertSame(Command::FAILURE, $this->grant(Uuid::generate(), self::ORGANIZATION), 'nobody was given');
        $this->assertSame(Command::FAILURE, $this->grant($this->account('REVOKED'), self::ORGANIZATION));
        $this->assertNotSame(Command::SUCCESS, $this->grant($lost, Uuid::generate()), 'an organization nobody has');
        $this->assertSame([], $this->memberships());
        $this->assertSame([], $this->grantsInTheTrail());
    }

    #[Test]
    public function theMigrationSaysHowManyItLeavesAndTouchesNone(): void
    {
        $this->seatMember($this->account(), self::ORGANIZATION);
        $this->account('REVOKED');
        $said = new BufferingLogger();

        $this->migration($said)->up(new Schema());
        $this->assertSame([], $said->cleanLogs());

        $this->account();
        $this->account('DEACTIVATED');
        $migration = $this->migration($said);
        $migration->up(new Schema());

        $lines = \array_column($said->cleanLogs(), 1);
        $this->assertCount(1, $lines);
        $this->assertIsString($lines[0]);
        $this->assertStringContainsString('2 account(s) belong to no organization', $lines[0]);

        foreach ($migration->getSql() as $query) {
            $this->assertStringNotContainsString('INTO membership', $query->getStatement());
        }
    }

    /** @return list<list<mixed>> who the trail says was made a member, by nobody signed in, and whose trail that is */
    private function grantsInTheTrail(): array
    {
        return $this->owner->fetchAllNumeric(
            "SELECT resource_id, organization_id FROM audit_log WHERE action = 'USER_MEMBERSHIP_GRANTED'"
            . " AND level = 'security' AND resource_type = 'User' AND actor_type = 'system'",
        );
    }

    /** Migrations are loaded by their own finder and not by the autoloader. */
    private function migration(LoggerInterface $logger): AbstractMigration
    {
        $files = \glob(__DIR__ . '/../../../../migrations/2026/Version20261229015900.php');
        $this->assertIsArray($files);
        $this->assertCount(1, $files);
        require_once $files[0];
        $class = 'DoctrineMigrations\\' . \basename($files[0], '.php');
        $this->assertTrue(\is_a($class, AbstractMigration::class, true));

        return new $class($this->owner, $logger);
    }

    /** @param list<string> $roles */
    private function grant(string $userId, ?string $organizationId, array $roles = ['VIEWER']): int
    {
        return $this->console()->run([
            'command' => 'identity:membership:grant',
            'userId' => $userId,
            '--role' => $roles,
            ...(null === $organizationId ? [] : ['--organization' => $organizationId]),
        ]);
    }

    private function console(): ApplicationTester
    {
        $kernel = self::$kernel;
        $this->assertInstanceOf(\Symfony\Component\HttpKernel\KernelInterface::class, $kernel);
        $application = new Application($kernel);
        $application->setAutoExit(false);

        return new ApplicationTester($application);
    }

    private function account(string $status = 'ACTIVE'): string
    {
        $id = Uuid::generate();
        $user = UserFixtureFactory::create($id, $id . '@erpify.test', 'a-password', $status);
        $user->pullDomainEvents();
        $this->service(UserRepository::class)->save($user);
        $this->service(EntityManagerInterface::class)->clear();

        return $id;
    }

    /** @return list<list<mixed>> */
    private function memberships(): array
    {
        return $this->owner->fetchAllNumeric('SELECT user_id, organization_id FROM membership ORDER BY user_id');
    }

    private function empty(): void
    {
        $this->owner->executeStatement(
            'TRUNCATE iam_invitation, iam_session, membership, organization, identity_user, event_store, audit_log '
            . 'CASCADE',
        );
    }
}
