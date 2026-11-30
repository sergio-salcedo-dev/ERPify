<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Iam\Identity;

use DateInterval;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Erpify\Iam\Identity\Infrastructure\Cli\ResetSecondFactorCommand;
use Erpify\Iam\Session\Domain\Entity\Session;
use Erpify\Iam\Session\Domain\Repository\SessionRepository;
use Erpify\Iam\Session\Domain\SessionId;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Clock\Domain\Clock;
use Erpify\Shared\Uuid\Domain\Uuid;
use Erpify\Tests\DataFixtures\UserFixtureFactory;
use Erpify\Tests\Functional\AuthenticatesFunctionalRequests;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The operator's reset for the installation whose last administrator lost both the authenticator and every recovery
 * code: run as `system` against the SOLE active administrator, it deletes the factor and its key and ends every
 * session, asking for no secret; it changes nothing on a dry run, on a run that cannot be asked, on an address naming
 * nobody, or for an identity without an enabled factor, and its exit codes say which.
 *
 * Every administrator already in the shared database is parked for the run and put back in `tearDown`, so "no other
 * administrator" is the state the command actually meets.
 *
 * @internal
 */
#[CoversClass(ResetSecondFactorCommand::class)]
final class ResetSecondFactorCommandTest extends KernelTestCase
{
    use AuthenticatesFunctionalRequests;
    use ResolvesContainerServices;
    use SeatsAnEnabledSecondFactor;

    private string $userId = '';

    private string $email = '';

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();

        $this->demoteEveryAdministrator();

        $this->userId = Uuid::generate();
        $this->email = \sprintf('sole-admin-%s@erpify.test', \str_replace('-', '', $this->userId));

        $entityManager = $this->service(EntityManagerInterface::class);
        $entityManager->persist(
            UserFixtureFactory::create($this->userId, $this->email, 'sole-admin-password', [Role::ADMIN->value]),
        );
        $entityManager->flush();
        $entityManager->clear();
    }

    protected function tearDown(): void
    {
        $connection = $this->service(Connection::class);

        $subjectColumns = ['iam_session' => 'user_id', 'event_store' => 'aggregate_id', 'audit_log' => 'resource_id'];

        foreach ($subjectColumns as $table => $column) {
            $connection->executeStatement(
                \sprintf('DELETE FROM %s WHERE %s = CAST(:id AS uuid)', $table, $column),
                ['id' => $this->userId],
            );
        }

        $this->forgetFactorOf($this->userId);
        $connection->executeStatement(
            'DELETE FROM identity_user WHERE id = CAST(:id AS uuid)',
            ['id' => $this->userId],
        );
        $this->restoreParkedAdministrators();

        parent::tearDown();
    }

    public function testItResetsTheSoleAdministratorsFactorAsTheSystemAndEndsItsSessions(): void
    {
        $this->seatEnabledFactor($this->userId);
        $this->seatSession();

        $tester = $this->tester();
        $exitCode = $tester->execute(['email' => $this->email, '--force' => true], ['interactive' => false]);

        $this->assertSame(Command::SUCCESS, $exitCode, $tester->getDisplay());
        $this->assertSame(0, $this->factorRows());
        $this->assertSame(0, $this->activeSessions());
        $this->assertSame(1, $this->resetRowsBySystem());
        $this->assertStringContainsString($this->userId, $tester->getDisplay());
    }

    public function testADryRunReportsTheTargetAndChangesNothing(): void
    {
        $this->seatEnabledFactor($this->userId);

        $tester = $this->tester();
        $exitCode = $tester->execute(['email' => $this->email, '--dry-run' => true]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertStringContainsString('second factor enabled', $tester->getDisplay());
        $this->assertSame(1, $this->factorRows());
        $this->assertSame(0, $this->resetRowsBySystem());
    }

    public function testARunThatCannotBeAskedIsRefusedWithoutForce(): void
    {
        $this->seatEnabledFactor($this->userId);

        $exitCode = $this->tester()->execute(['email' => $this->email], ['interactive' => false]);

        $this->assertSame(Command::INVALID, $exitCode);
        $this->assertSame(1, $this->factorRows());
    }

    public function testAnAnswerOfNoChangesNothing(): void
    {
        $this->seatEnabledFactor($this->userId);

        $tester = $this->tester();
        $tester->setInputs(['no']);

        $exitCode = $tester->execute(['email' => $this->email]);

        $this->assertSame(Command::SUCCESS, $exitCode);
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

    private function activeSessions(): int
    {
        $count = $this->service(Connection::class)->fetchOne(
            "SELECT count(*) FROM iam_session WHERE user_id = CAST(:id AS uuid) AND status = 'ACTIVE'",
            ['id' => $this->userId],
        );
        $this->assertIsNumeric($count);

        return (int) $count;
    }

    private function resetRowsBySystem(): int
    {
        $count = $this->service(Connection::class)->fetchOne(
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
