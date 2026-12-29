<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Organization\Organization;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Organization\Organization\Domain\Entity\Organization;
use Erpify\Organization\Organization\Domain\Repository\OrganizationRepository;
use Erpify\Organization\Organization\Infrastructure\Cli\CommandTenantListener;
use Erpify\Shared\Tenancy\Infrastructure\ScopedTenantContext;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * The `--organization` option through the console application itself, whose events a `CommandTester` never
 * dispatches: a real command that declares it, over real organizations.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(CommandTenantListener::class)]
final class CommandTenantFunctionalTest extends KernelTestCase
{
    use ResolvesContainerServices;

    private const string TRUNCATE_SQL
        = 'TRUNCATE iam_invitation, membership, organization, identity_user, event_store, audit_log CASCADE';

    private const string INVITEE = 'command-tenant@erpify.test';

    private Connection $connection;

    private ApplicationTester $console;

    #[Override]
    protected function setUp(): void
    {
        $application = new Application(self::bootKernel());
        $application->setAutoExit(false);

        $this->console = new ApplicationTester($application);
        $this->connection = $this->service(EntityManagerInterface::class)->getConnection();
        OwnerConnection::beside($this->connection)->executeStatement(self::TRUNCATE_SQL);
    }

    protected function tearDown(): void
    {
        OwnerConnection::beside($this->connection)->executeStatement(self::TRUNCATE_SQL);
        parent::tearDown();
    }

    #[Test]
    public function withOneOrganizationTheOptionMayBeLeftOutOrNameIt(): void
    {
        $organizationId = $this->provision();

        $this->assertSame(Command::SUCCESS, $this->invite());
        $this->assertSame(Command::SUCCESS, $this->invite('second-' . self::INVITEE, $organizationId));
        $this->assertNull(
            $this->service(ScopedTenantContext::class)->organizationIdIfAny(),
            'a command that ended left its organization in context',
        );
    }

    #[Test]
    public function anOrganizationTheInstallationDoesNotHoldStopsTheCommandBeforeItWrites(): void
    {
        $this->provision();

        $this->assertNotSame(Command::SUCCESS, $this->invite(self::INVITEE, Uuid::generate()));
        $this->assertNothingWasInvited();
    }

    #[Test]
    public function withTwoOrganizationsLeavingItOutStopsTheCommandBeforeItWrites(): void
    {
        $this->provision();
        $this->provision();

        $this->assertNotSame(Command::SUCCESS, $this->invite());
        $this->assertStringContainsString('--organization', $this->console->getDisplay());
        $this->assertNothingWasInvited();
    }

    /** Each organization has its own invitation to one address, and a command acts on those of the one it is told. */
    #[Test]
    public function withTwoOrganizationsEachCommandActsForTheOneItIsTold(): void
    {
        [$ours, $theirs] = [$this->provision(), $this->provision()];
        $this->assertSame(Command::SUCCESS, $this->invite(organizationId: $ours));
        $this->assertSame(Command::SUCCESS, $this->invite(organizationId: $theirs));
        $this->assertNotSame(Command::SUCCESS, $this->invite(organizationId: $theirs), 'it has one pending already');
        $owner = OwnerConnection::beside($this->connection);
        $id = $owner->fetchOne('SELECT id FROM iam_invitation WHERE organization_id = ?', [$theirs]);
        $act = fn (string $command, string $organizationId): int => $this->console->run([
            'command' => $command,
            'invitationId' => $id,
            '--organization' => $organizationId,
        ]);

        $this->assertNotSame(Command::SUCCESS, $act('iam:invitation:resend', $ours));
        $this->assertNotSame(Command::SUCCESS, $act('iam:invitation:revoke', $ours));
        $this->assertSame(Command::SUCCESS, $act('iam:invitation:resend', $theirs));
        $this->assertSame(Command::SUCCESS, $act('iam:invitation:revoke', $theirs));

        $this->assertSame(
            [$ours => 'SENT', $theirs => 'REVOKED'],
            $owner->fetchAllKeyValue('SELECT organization_id, status FROM iam_invitation'),
        );
    }

    #[Test]
    public function itClosesAfterEveryOtherListenerOfTheCommandsEnd(): void
    {
        $listeners = $this->service(EventDispatcherInterface::class)->getListeners(ConsoleEvents::TERMINATE);
        $last = \array_last($listeners);

        $this->assertGreaterThan(3, \count($listeners), 'the reporters this has to outlast are not registered');
        $this->assertIsArray($last);
        $this->assertInstanceOf(CommandTenantListener::class, $last[0]);
    }

    private function provision(): string
    {
        $id = Uuid::generate();
        $this->service(OrganizationRepository::class)->save(Organization::provision($id, 'ACME'));

        return $id;
    }

    private function invite(string $email = self::INVITEE, ?string $organizationId = null): int
    {
        return $this->console->run([
            'command' => 'iam:invitation:create',
            'email' => $email,
            ...(null === $organizationId ? [] : ['--organization' => $organizationId]),
        ]);
    }

    private function assertNothingWasInvited(): void
    {
        $this->assertFalse(OwnerConnection::beside($this->connection)->fetchOne('SELECT 1 FROM iam_invitation'));
        $this->assertFalse(
            $this->connection->fetchOne('SELECT 1 FROM identity_user WHERE email = ?', [self::INVITEE]),
        );
    }
}
