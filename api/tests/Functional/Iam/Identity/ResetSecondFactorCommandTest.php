<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use DateInterval;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Application\TotpSecretVault;
use Erpify\Iam\Identity\Infrastructure\Cli\ResetSecondFactorCommand;
use Erpify\Iam\Identity\Infrastructure\Messenger\Maintenance\DeliverOwedAdministratorAlertsHandler;
use Erpify\Iam\Identity\Infrastructure\Messenger\Maintenance\DeliverOwedAdministratorAlertsMessage;
use Erpify\Iam\Session\Domain\Entity\Session;
use Erpify\Iam\Session\Domain\Repository\SessionRepository;
use Erpify\Iam\Session\Domain\SessionId;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\DataFixtures\UserFixtureFactory;
use Erpify\Tests\Functional\AuthenticatesFunctionalRequests;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Mailer\EventListener\MessageLoggerListener;
use Symfony\Component\Mime\Email;

/**
 * The operator's reset for the installation whose last administrator lost both the authenticator and every recovery
 * code: run as `system` against the SOLE active administrator, it deletes the factor and its key and ends every
 * session, asking for no secret; a locked factor needs `--confirm-locked`; it changes nothing on a dry run, on a run
 * that cannot be asked, on an address naming nobody, or for an identity without an enabled factor, and its exit codes
 * say which.
 *
 * Every administrator already in the shared database is parked for the run and put back in `tearDown`, so "no other
 * administrator" is the state the command actually meets.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the console, the identity, its factor, its sessions, the keystore
 *                                                   and the mailer the reset answers to
 */
#[CoversClass(ResetSecondFactorCommand::class)]
final class ResetSecondFactorCommandTest extends KernelTestCase
{
    use AuthenticatesFunctionalRequests;
    use ResolvesContainerServices;
    use SeatsAnEnabledSecondFactor;

    private const string RESET_SUBJECT = 'Two-step verification was reset on your ERPify account';

    private const string ALERT_SUBJECT = 'Two-step verification reset on an ERPify administrator account';

    private string $userId = '';

    private string $email = '';

    private string $otherAdminId = '';

    /** @var list<string> the keystore scopes the seated factors created, removed in `tearDown` */
    private array $seatedScopes = [];

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();

        $this->demoteEveryAdministrator();

        $this->userId = Uuid::generate();
        $this->email = \sprintf('sole-admin-%s@erpify.test', \str_replace('-', '', $this->userId));
        $this->persistAdministrator($this->userId, $this->email);
    }

    protected function tearDown(): void
    {
        $connection = $this->service(Connection::class);
        $subjectColumns = [
            'iam_session' => 'user_id',
            'event_store' => 'aggregate_id',
            'audit_log' => 'resource_id',
            'identity_owed_administrator_alert' => 'user_id',
        ];

        foreach ($subjectColumns as $table => $column) {
            OwnerConnection::beside($connection)->executeStatement(
                \sprintf('DELETE FROM %s WHERE %s = CAST(:id AS uuid)', $table, $column),
                ['id' => $this->userId],
            );
        }

        foreach ($this->seatedScopes as $scope) {
            $connection->executeStatement(
                'DELETE FROM dek_keystore WHERE encryption_scope_id = :scope',
                ['scope' => $scope],
            );
        }

        $this->forgetFactorOf($this->userId);

        foreach (\array_filter([$this->userId, $this->otherAdminId]) as $id) {
            $connection->executeStatement('DELETE FROM identity_user WHERE id = CAST(:id AS uuid)', ['id' => $id]);
        }

        $this->restoreParkedAdministrators();

        parent::tearDown();
    }

    public function testItResetsTheSoleAdministratorsFactorAsTheSystemAndEndsItsSessions(): void
    {
        $this->seat();
        $this->seatSession();

        $tester = $this->tester();
        $exitCode = $tester->execute(['email' => $this->email, '--force' => true], ['interactive' => false]);

        $this->assertSame(Command::SUCCESS, $exitCode, $tester->getDisplay());
        $this->assertSame(0, $this->factorRows());
        $this->assertSame(0, $this->activeSessions());
        $this->assertSame(1, $this->resetRowsBySystem());
        $this->assertStringContainsString($this->userId, $tester->getDisplay());
    }

    /**
     * The address is the operator's typing, so it is read the way sign-in reads it: case and edge whitespace folded.
     */
    public function testAnAddressSpelledWithOtherCaseAndPaddingNamesTheSameIdentity(): void
    {
        $this->seat();

        $exitCode = $this->tester()->execute(
            ['email' => '  ' . \strtoupper($this->email) . ' ', '--force' => true],
            ['interactive' => false],
        );

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertSame(0, $this->factorRows());
    }

    /**
     * With no administrator but the target active, the command is the only lever; with another one active, that
     * administrator is owed the alert just as the back-office reset owes it, the actor being `system`, and the tick
     * delivers it.
     */
    public function testAnAdministratorTargetAlertsTheOtherActiveAdministratorsUnderTheSystemActor(): void
    {
        $this->otherAdminId = Uuid::generate();
        $otherAdminEmail = \sprintf('other-admin-%s@erpify.test', \str_replace('-', '', $this->otherAdminId));
        $this->persistAdministrator($this->otherAdminId, $otherAdminEmail);
        $this->seat();

        $exitCode = $this->tester()->execute(['email' => $this->email, '--force' => true], ['interactive' => false]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertSame([$this->email], $this->recipientsOf(self::RESET_SUBJECT));
        $this->assertSame([], $this->recipientsOf(self::ALERT_SUBJECT), 'the command mailed an administrator');

        $this->service(DeliverOwedAdministratorAlertsHandler::class)(new DeliverOwedAdministratorAlertsMessage());

        $this->assertSame([$otherAdminEmail], $this->recipientsOf(self::ALERT_SUBJECT));
        $this->assertSame(1, $this->resetRowsBySystem());
    }

    public function testALockedFactorIsResetOnlyWithConfirmLocked(): void
    {
        $this->seat();
        $this->lockSecondStepOf($this->userId);

        $refused = $this->tester()->execute(['email' => $this->email, '--force' => true], ['interactive' => false]);

        $this->assertSame(Command::INVALID, $refused);
        $this->assertSame(1, $this->factorRows());

        $confirmed = $this->tester()->execute(
            ['email' => $this->email, '--force' => true, '--confirm-locked' => true],
            ['interactive' => false],
        );

        $this->assertSame(Command::SUCCESS, $confirmed);
        $this->assertSame(0, $this->factorRows());
    }

    public function testADryRunReportsTheTargetAndTheLockAndChangesNothingEvenWithForce(): void
    {
        $this->seat();
        $this->lockSecondStepOf($this->userId);

        $tester = $this->tester();
        $exitCode = $tester->execute(['email' => $this->email, '--dry-run' => true, '--force' => true]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertStringContainsString('enabled and LOCKED', $tester->getDisplay());
        $this->assertStringContainsString('nothing was reset', $tester->getDisplay());
        $this->assertSame(1, $this->factorRows());
        $this->assertSame(0, $this->resetRowsBySystem());
    }

    public function testARunThatCannotBeAskedIsRefusedWithoutForce(): void
    {
        $this->seat();

        $exitCode = $this->tester()->execute(['email' => $this->email], ['interactive' => false]);

        $this->assertSame(Command::INVALID, $exitCode);
        $this->assertSame(1, $this->factorRows());
    }

    public function testAnAnswerOfNoChangesNothing(): void
    {
        $this->seat();

        $tester = $this->tester();
        $tester->setInputs(['no']);

        $exitCode = $tester->execute(['email' => $this->email]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertStringContainsString('nothing was reset', $tester->getDisplay());
        $this->assertSame(1, $this->factorRows());
    }

    public function testAnAddressNamingNobodyIsACommandLineToRepair(): void
    {
        foreach (['nobody-' . $this->email, ''] as $email) {
            $exitCode = $this->tester()->execute(['email' => $email, '--force' => true], ['interactive' => false]);

            $this->assertSame(Command::INVALID, $exitCode, $email);
        }
    }

    public function testAnIdentityWithoutAnEnabledFactorHasNothingToReset(): void
    {
        $tester = $this->tester();
        $exitCode = $tester->execute(['email' => $this->email, '--force' => true], ['interactive' => false]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertStringContainsString('Nothing to reset', $tester->getDisplay());
        $this->assertSame(0, $this->resetRowsBySystem());
    }

    private function tester(): CommandTester
    {
        $application = new Application(self::bootKernel());

        return new CommandTester($application->find('identity:second-factor:reset'));
    }

    private function persistAdministrator(string $id, string $email): void
    {
        $entityManager = $this->service(EntityManagerInterface::class);
        $entityManager->persist(UserFixtureFactory::create($id, $email, 'admin-password'));
        $entityManager->flush();
        $entityManager->clear();
        $this->seatMember($id, roleValues: [Role::ADMIN->value]);
    }

    private function seat(): void
    {
        $this->seatEnabledFactor($this->userId);

        $scopeId = $this->service(Connection::class)->fetchOne(
            'SELECT scope_id FROM identity_totp_factor WHERE user_id = CAST(:id AS uuid)',
            ['id' => $this->userId],
        );
        $this->assertIsString($scopeId);
        $this->seatedScopes[] = TotpSecretVault::scopeOf($scopeId)->toString();
    }

    private function seatSession(): void
    {
        $session = Session::start(
            SessionId::generate()->toString(),
            $this->userId,
            self::FUNCTIONAL_ORGANIZATION_ID,
            'Sole administrator device',
            '127.0.0.1',
            $this->service(Clock::class)->now()->add(new DateInterval('P1D')),
        );
        $session->pullDomainEvents();
        $this->service(SessionRepository::class)->save($session);
        $this->assertSame(1, $this->activeSessions());
    }

    /**
     * @return list<string> the addresses the run mailed under `$subject`
     */
    private function recipientsOf(string $subject): array
    {
        $logger = self::getContainer()->get('mailer.message_logger_listener');
        $this->assertInstanceOf(MessageLoggerListener::class, $logger);

        $recipients = [];

        foreach ($logger->getEvents()->getMessages() as $message) {
            if ($message instanceof Email && $subject === $message->getSubject()) {
                foreach ($message->getTo() as $address) {
                    $recipients[] = $address->getAddress();
                }
            }
        }

        return $recipients;
    }

    private function activeSessions(): int
    {
        $count = OwnerConnection::beside($this->service(Connection::class))->fetchOne(
            "SELECT count(*) FROM iam_session WHERE user_id = CAST(:id AS uuid) AND status = 'ACTIVE'",
            ['id' => $this->userId],
        );
        $this->assertIsNumeric($count);

        return (int) $count;
    }

    private function resetRowsBySystem(): int
    {
        $count = OwnerConnection::beside($this->service(Connection::class))->fetchOne(
            "SELECT count(*) FROM audit_log WHERE action = 'SECOND_FACTOR_RESET' AND actor_type = 'system' "
            . 'AND resource_id = CAST(:id AS uuid)',
            ['id' => $this->userId],
        );
        $this->assertIsNumeric($count);

        return (int) $count;
    }

    private function factorRows(): int
    {
        $count = $this->service(Connection::class)->fetchOne(
            'SELECT count(*) FROM identity_totp_factor WHERE user_id = CAST(:id AS uuid)',
            ['id' => $this->userId],
        );
        $this->assertIsNumeric($count);

        return (int) $count;
    }
}
