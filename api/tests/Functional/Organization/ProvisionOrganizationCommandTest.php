<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Organization;

use Doctrine\DBAL\Connection;
use Erpify\Organization\Organization\Application\FirstAdministrator;
use Erpify\Organization\Organization\Infrastructure\Cli\ProvisionOrganizationCommand;
use Erpify\Tests\Double\Tenancy\FixedIsolationDebts;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeatsAnOrganization;
use Erpify\Tests\Support\Database\OwnerConnection;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

/**
 * What the operator types, pipes in or leaves out, and what they are told to do next.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the console, a process and the use case behind them
 */
#[CoversClass(ProvisionOrganizationCommand::class)]
final class ProvisionOrganizationCommandTest extends KernelTestCase
{
    use ResolvesContainerServices;
    use SeatsAnOrganization;

    private const string ADDRESS = 'first-admin@erpify.test';

    private Connection $owner;

    #[Override]
    protected function setUp(): void
    {
        self::bootKernel();
        $this->owner = OwnerConnection::beside($this->service(Connection::class));
        $this->empty();
    }

    protected function tearDown(): void
    {
        $this->empty();
        parent::tearDown();
    }

    #[Test]
    public function theAddressIsAskedForAtTheTerminal(): void
    {
        $this->seatOrganization();
        $tester = $this->tester();
        $tester->setInputs([self::ADDRESS]);

        $this->assertSame(Command::SUCCESS, $tester->execute(['name' => 'Other Corp']), $tester->getDisplay());
        $this->assertStringContainsString("first administrator's email", $tester->getDisplay());
        $this->assertSame([self::ADDRESS], $this->people());
        self::assertEmailCount(1);
    }

    #[Test]
    public function theAddressIsReadFromStandardInputWhenTheOptionSaysSo(): void
    {
        $this->seatOrganization();
        $tester = $this->tester();
        $tester->setInputs([self::ADDRESS]);

        $exit = $tester->execute(
            ['name' => 'Other Corp', '--administrator-from-stdin' => true],
            ['interactive' => false],
        );

        $this->assertSame(Command::SUCCESS, $exit, $tester->getDisplay());
        $this->assertStringNotContainsString(self::ADDRESS, $tester->getDisplay());
        $this->assertSame([self::ADDRESS], $this->people());
    }

    #[Test]
    public function standardInputThatHoldsNoAddressCreatesNothing(): void
    {
        $tester = $this->tester();
        $tester->setInputs(['   ']);

        $exit = $tester->execute(['name' => 'Corp', '--administrator-from-stdin' => true], ['interactive' => false]);

        $this->assertSame(Command::INVALID, $exit);
        $this->assertSame([], $this->organizations());
    }

    #[Test]
    public function aFurtherOneWithNobodyToAdministerItIsRefusedAndTheWaysToNameOneAreGiven(): void
    {
        $this->seatOrganization();
        $tester = $this->tester();

        $this->assertSame(Command::FAILURE, $tester->execute(['name' => 'Other Corp'], ['interactive' => false]));
        $this->assertStringContainsString('--administrator-from-stdin', $tester->getDisplay());
        $this->assertCount(1, $this->organizations());
    }

    #[Test]
    public function aRefusalSaysWhatToChooseInstead(): void
    {
        $this->seatOrganization();
        $this->owner->executeStatement("UPDATE organization SET name = 'Corp'");
        $tester = $this->tester();
        $tester->setInputs([self::ADDRESS]);

        $this->assertSame(Command::FAILURE, $tester->execute(['name' => 'corp']));
        $this->assertStringContainsString('has that name', $tester->getDisplay());
        $this->assertSame([], $this->people());
    }

    #[Test]
    public function aRefusalListsWhatTheInstallationHasToSettle(): void
    {
        $this->seatOrganization();
        $tester = new CommandTester(new ProvisionOrganizationCommand(SettledProvisioning::over(
            self::getContainer(),
            debts: new FixedIsolationDebts('bank is not isolated yet.', 'image is not isolated yet.'),
        )));

        $this->assertSame(Command::FAILURE, $tester->execute(['name' => 'Other Corp'], ['interactive' => false]));
        $this->assertStringContainsString('* bank is not isolated yet.', $tester->getDisplay());
        $this->assertStringContainsString('* image is not isolated yet.', $tester->getDisplay());
        $this->assertCount(1, $this->organizations());
    }

    /**
     * A deployment runs it with no terminal, and a standard input that stays open and says nothing must not hold it.
     */
    #[Test]
    public function withNoTerminalItNeverWaitsForAnAddress(): void
    {
        $silent = new InputStream();
        $process = new Process(
            [PHP_BINARY, 'bin/console', 'organization:provision', 'First Corp'],
            \dirname(__DIR__, 3),
            ['APP_ENV' => 'test'],
            $silent,
            60,
        );

        try {
            $process->run();
        } finally {
            $silent->close();
        }

        $said = $process->getOutput() . $process->getErrorOutput();
        $this->assertSame(Command::SUCCESS, $process->getExitCode(), $said);
        $this->assertStringContainsString('organization:administrator:create', $process->getOutput());
        $this->assertSame(['First Corp'], $this->organizations());
    }

    /**
     * The organization is committed when the mail fails, so the operator is told what is left to do, by a command
     * that does it.
     */
    #[Test]
    public function aMailThatDidNotLeaveEndsWithTheCommandThatSendsItAgain(): void
    {
        $this->seatOrganization();
        $tester = $this->tester(new AdministratorWhoseMailFails($this->service(FirstAdministrator::class)));
        $tester->setInputs([self::ADDRESS]);

        $this->assertSame(
            ProvisionOrganizationCommand::INVITATION_NOT_SENT,
            $tester->execute(['name' => 'Other Corp']),
            $tester->getDisplay(),
        );
        $this->assertCount(2, $this->organizations());
        self::assertEmailCount(0);

        $this->assertSame(1, \preg_match('/^iam:invitation:resend .+$/m', $tester->getDisplay(), $printed));
        $application = new Application(self::$kernel ?? self::bootKernel());
        $application->setAutoExit(false);
        $output = new BufferedOutput();

        $this->assertSame(Command::SUCCESS, $application->run(new StringInput($printed[0]), $output), $output->fetch());
        self::assertEmailCount(1);
    }

    private function tester(?FirstAdministrator $firstAdministrator = null): CommandTester
    {
        return new CommandTester(new ProvisionOrganizationCommand(
            SettledProvisioning::over(self::getContainer(), firstAdministrator: $firstAdministrator),
        ));
    }

    /**
     * @return list<mixed>
     */
    private function people(): array
    {
        return $this->owner->fetchFirstColumn('SELECT email FROM identity_user');
    }

    /**
     * @return list<mixed>
     */
    private function organizations(): array
    {
        return $this->owner->fetchFirstColumn('SELECT name FROM organization');
    }

    private function empty(): void
    {
        $this->owner->executeStatement(
            'TRUNCATE iam_invitation, membership, organization, identity_user, event_store, audit_log CASCADE',
        );
    }
}
