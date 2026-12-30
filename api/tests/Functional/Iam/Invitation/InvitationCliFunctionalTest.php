<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Invitation;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Invitation\Domain\Entity\Invitation;
use Erpify\Iam\Invitation\Domain\Enum\InvitationStatus;
use Erpify\Iam\Invitation\Domain\Repository\InvitationRepository;
use Erpify\Iam\Invitation\Infrastructure\Cli\CreateInvitationCommand;
use Erpify\Iam\Invitation\Infrastructure\Cli\ResendInvitationCommand;
use Erpify\Iam\Invitation\Infrastructure\Cli\RevokeInvitationCommand;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Console\Infrastructure\LostConnection;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\Functional\LosesTheConnectionAtCommit;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Drives the invitation CLI end-to-end against REAL Postgres: create emits a SENT invitation to an address and creates
 * nobody; revoke and resend transition it. The accept token reaches stdout only under `--show-token`, which these tests
 * pass wherever they need to read it.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(CreateInvitationCommand::class)]
#[CoversClass(RevokeInvitationCommand::class)]
#[CoversClass(ResendInvitationCommand::class)]
#[CoversClass(LostConnection::class)]
#[CoversClass(\Erpify\Iam\Invitation\Infrastructure\Mail\SymfonyInvitationEmailSender::class)]
final class InvitationCliFunctionalTest extends KernelTestCase
{
    use LosesTheConnectionAtCommit;
    use ResolvesContainerServices;
    use SeatsAnOrganization;

    private const string TRUNCATE_SQL
        = 'TRUNCATE iam_invitation, iam_session, membership, organization, identity_user, event_store, audit_log '
        . 'CASCADE';

    private Connection $connection;

    private EntityManagerInterface $entityManager;

    private Application $application;

    #[Override]
    protected function setUp(): void
    {
        $kernel = self::bootKernel();

        $this->entityManager = $this->service(EntityManagerInterface::class);
        $this->connection = $this->entityManager->getConnection();
        $this->application = new Application($kernel);

        $this->truncate();
        $this->enterOrganization();
    }

    protected function tearDown(): void
    {
        $this->truncate();
        parent::tearDown();
    }

    public function testCreateEmitsASentInvitationPrintsTheTokenAndCreatesNobody(): void
    {
        $tester = $this->create('Invitee@erpify.test', 'EDITOR');

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $token = $this->printedToken($tester);
        $this->assertStringContainsString('.', $token);

        $this->entityManager->clear();
        $invitation = $this->service(InvitationRepository::class)->findByIdFresh($this->tokenSelector($token));
        $this->assertInstanceOf(Invitation::class, $invitation);
        $this->assertSame(InvitationStatus::SENT, $invitation->status());
        $this->assertSame('invitee@erpify.test', $invitation->address());
        $this->assertSame([Role::EDITOR], $invitation->roles());
        $this->assertNobodyExists();
    }

    /** Nothing is left of whom it was for, so there is nobody to erase before the address is invited again. */
    public function testARevokedInvitationForgetsTheAddressWhichCanBeInvitedAgainAtOnce(): void
    {
        $email = 'to-revoke@erpify.test';
        $invitationId = $this->tokenSelector($this->printedToken($this->create($email, Role::ADMIN->value)));
        $this->assertSame(Command::FAILURE, $this->create($email)->getStatusCode(), 'the address has one pending');

        $tester = new CommandTester($this->application->find('iam:invitation:revoke'));
        $tester->execute(['invitationId' => $invitationId]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertSame(
            [['REVOKED', null, null]],
            OwnerConnection::beside($this->connection)
                ->fetchAllNumeric('SELECT status, address, roles FROM iam_invitation'),
        );
        $this->assertNobodyExists();

        $secondId = $this->tokenSelector($this->printedToken($this->create($email)));
        $this->assertNotSame($invitationId, $secondId);
    }

    public function testResendReissuesAFreshToken(): void
    {
        $firstToken = $this->printedToken($this->create('to-resend@erpify.test'));
        $invitationId = $this->tokenSelector($firstToken);

        $tester = new CommandTester($this->application->find('iam:invitation:resend'));
        $tester->execute(['invitationId' => $invitationId, '--show-token' => true]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $secondToken = $this->printedToken($tester);
        $this->assertStringStartsWith($invitationId . '.', $secondToken);
        $this->assertNotSame($firstToken, $secondToken);
    }

    /** Whether it was written is not known, so it is not said that it was not. */
    public function testAConnectionLostWhileItCommitsIsNotSaidToHaveWrittenNothing(): void
    {
        $owner = OwnerConnection::beside($this->connection);
        $invitationId = $this->tokenSelector($this->printedToken($this->create('to-resend@erpify.test')));
        $resend = new CommandTester($this->application->find('iam:invitation:resend'));

        $exit = $this->losingTheConnectionAtTheCommitOf(
            $owner,
            'UPDATE ON iam_invitation',
            static fn (): int => $resend->execute(['invitationId' => $invitationId]),
        );

        $this->assertSame(Command::FAILURE, $exit);
        $this->assertStringContainsString('the previous link may be dead', $this->said($resend));

        $this->connection->close();
        $create = $this->losingTheConnectionAtTheCommitOf(
            $owner,
            'INSERT ON iam_invitation',
            fn (): CommandTester => $this->create('another@erpify.test'),
        );

        $this->assertSame(Command::FAILURE, $create->getStatusCode());
        $this->assertStringContainsString('the invitation may exist', $this->said($create));
    }

    private function said(CommandTester $tester): string
    {
        return (string) \preg_replace('/\s+/', ' ', $tester->getDisplay());
    }

    public function testCreateRejectsAnUnknownRole(): void
    {
        $tester = $this->create('bad-role@erpify.test', 'NOT_A_ROLE');

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
        $this->assertFalse(
            OwnerConnection::beside($this->connection)->fetchOne('SELECT 1 FROM iam_invitation'),
            'an invitation was sent for a role there is not',
        );
    }

    public function testRevokeRejectsAMissingInvitation(): void
    {
        $tester = new CommandTester($this->application->find('iam:invitation:revoke'));
        $tester->execute(['invitationId' => Uuid::generate()]);

        $this->assertSame(Command::FAILURE, $tester->getStatusCode());
    }

    /**
     * `--show-token` is explicit here because the command's default is silence: the raw token is a credential
     * and stdout is not a private channel. A test that needs the token asks for it, exactly as an operator does.
     */
    private function create(string $email, string ...$roles): CommandTester
    {
        $tester = new CommandTester($this->application->find('iam:invitation:create'));
        $tester->execute(['email' => $email, 'roles' => $roles, '--show-token' => true]);

        return $tester;
    }

    private function assertNobodyExists(): void
    {
        foreach (['identity_user', 'membership'] as $table) {
            $this->assertFalse(
                OwnerConnection::beside($this->connection)->fetchOne('SELECT 1 FROM ' . $table),
                $table,
            );
        }
    }

    private function printedToken(CommandTester $tester): string
    {
        $lines = \array_values(\array_filter(
            \array_map(trim(...), \explode("\n", $tester->getDisplay())),
            static fn (string $line): bool => \str_contains($line, '.') && !\str_contains($line, ' '),
        ));
        $this->assertNotEmpty($lines, 'the command must print the accept token');

        return $lines[0];
    }

    private function tokenSelector(string $token): string
    {
        return \substr($token, 0, (int) \strpos($token, '.'));
    }

    private function truncate(): void
    {
        OwnerConnection::beside($this->connection)->executeStatement(self::TRUNCATE_SQL);
    }
}
