<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Organization;

use Doctrine\DBAL\Connection;
use Erpify\Organization\Organization\Application\FirstAdministrator;
use Erpify\Organization\Organization\Infrastructure\Cli\ProvisionOrganizationCommand;
use Erpify\Shared\Persistence\Infrastructure\Migration\PendingMigrations;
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
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

/**
 * What the operator types, pipes in or leaves out, and what they are told to do next.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.TooManyPublicMethods") one test for each way of typing it
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the console, a process and the use case behind them
 */
#[CoversClass(ProvisionOrganizationCommand::class)]
final class ProvisionOrganizationCommandTest extends KernelTestCase
{
    use ResolvesContainerServices;
    use SeatsAnOrganization;

    private const string ADDRESS = 'first-admin@erpify.test';

    private const string PROMPT = "The first administrator's email";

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
        $this->assertStringContainsString(self::PROMPT, $tester->getDisplay());
        $this->assertSame([self::ADDRESS], $this->invited());
        self::assertEmailCount(1);
        $this->assertStringContainsString($this->resendOfTheInvitation(), $tester->getDisplay());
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
        $this->assertSame([self::ADDRESS], $this->invited());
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

        $this->assertSame(Command::FAILURE, $tester->execute(
            ['name' => 'Other Corp', '--without-administrator' => true],
            ['interactive' => false],
        ));
        $this->assertStringContainsString('--administrator-from-stdin', $tester->getDisplay());
        $this->assertCount(1, $this->organizations());
    }

    #[Test]
    public function whoAdministersItIsSaidOnce(): void
    {
        $tester = $this->tester();

        $this->assertSame(Command::INVALID, $tester->execute([
            'name' => 'Corp',
            '--administrator-from-stdin' => true,
            '--without-administrator' => true,
        ]));
        $this->assertSame([], $this->organizations());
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
        $this->assertStringNotContainsString(self::PROMPT, $tester->getDisplay());
        $this->assertSame([], $this->invited());
    }

    #[Test]
    public function aRefusalListsWhatTheInstallationHasToSettle(): void
    {
        $this->seatOrganization();
        $tester = new CommandTester(new ProvisionOrganizationCommand(SettledProvisioning::over(
            self::getContainer(),
            debts: new FixedIsolationDebts('bank is not isolated yet.', 'image is not isolated yet.'),
        ), $this->service(PendingMigrations::class)));

        $tester->setInputs([self::ADDRESS]);

        $this->assertSame(Command::FAILURE, $tester->execute(['name' => 'Other Corp']));
        $this->assertStringNotContainsString(self::PROMPT, $tester->getDisplay());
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
        $process = $this->console($silent, 'First Corp', '--without-administrator');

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
     * The organization would be there with nobody in it, and the same command could not be run again for its name.
     */
    #[Test]
    public function anAddressPipedInAndNotAnnouncedIsNotDropped(): void
    {
        $process = $this->console(self::ADDRESS . "\n", 'First Corp');
        $process->run();

        $this->assertSame(Command::INVALID, $process->getExitCode(), $process->getErrorOutput());
        $this->assertStringContainsString('--administrator-from-stdin', $process->getOutput());
        $this->assertStringContainsString('--without-administrator', $process->getOutput());
        $this->assertStringNotContainsString(self::ADDRESS, $process->getOutput() . $process->getErrorOutput());
        $this->assertSame([], $this->organizations());
    }

    /**
     * The trail gets its organization in a migration, so before it the row of the creation cannot be written. What the
     * operator needs then is the way out, and not the driver's words.
     */
    #[Test]
    public function aSchemaBehindTheCodeIsSaidToBe(): void
    {
        $newer = \sys_get_temp_dir() . '/migrations-' . \bin2hex(\random_bytes(8));
        \mkdir($newer . '/2099', recursive: true);
        \touch($newer . '/2099/Version20991231000000.php');

        try {
            $said = $this->saidWhenAStatementFails(new PendingMigrations($newer, $this->service(Connection::class)));
        } finally {
            \unlink($newer . '/2099/Version20991231000000.php');
            \rmdir($newer . '/2099');
            \rmdir($newer);
        }

        $this->assertStringContainsString('behind this release: 1 of its migrations', $said);
        $this->assertStringContainsString('An upgrade refused for want of an organization', $said);
        $this->assertStringNotContainsString('Could not provision', $said);
    }

    #[Test]
    public function aStatementThatFailsOverACurrentSchemaIsReportedAsItIs(): void
    {
        $said = $this->saidWhenAStatementFails($this->service(PendingMigrations::class));

        $this->assertStringContainsString('Could not provision', $said);
        $this->assertStringNotContainsString('behind this release', $said);
    }

    private function saidWhenAStatementFails(PendingMigrations $migrations): string
    {
        $connection = $this->service(Connection::class);
        $tester = new CommandTester(new ProvisionOrganizationCommand(
            SettledProvisioning::over(
                self::getContainer(),
                firstAdministrator: new AdministratorInvitedAndThenLost(
                    $this->service(FirstAdministrator::class),
                    static fn (): mixed => $connection->fetchOne('SELECT 1 FROM a_table_of_a_later_release'),
                ),
            ),
            $migrations,
        ));
        $tester->setInputs([self::ADDRESS]);

        $this->assertSame(Command::FAILURE, $tester->execute(['name' => 'Corp']));
        $this->assertSame([], $this->organizations());

        return (string) \preg_replace('/\s+/', ' ', $tester->getDisplay());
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

    /** Whoever runs it from a script says `--quiet`, and has to be left with what only this output holds. */
    #[Test]
    public function underQuietAMailThatDidNotLeaveIsSaidOnTheErrorOutputWithTheCommand(): void
    {
        $this->seatOrganization();
        $tester = $this->tester(new AdministratorWhoseMailFails($this->service(FirstAdministrator::class)));

        $this->assertSame(ProvisionOrganizationCommand::INVITATION_NOT_SENT, $this->quietly($tester, self::ADDRESS));
        $this->assertSame('', $tester->getDisplay());
        $this->assertStringContainsString('could not be sent', $tester->getErrorOutput());
        $this->assertStringContainsString($this->resendOfTheInvitation(), $tester->getErrorOutput());
    }

    #[Test]
    public function underQuietEveryRefusalIsSaidOnTheErrorOutput(): void
    {
        $this->seatOrganization();
        $owing = new CommandTester(new ProvisionOrganizationCommand(
            SettledProvisioning::over(
                self::getContainer(),
                debts: new FixedIsolationDebts('bank is not isolated yet.', 'image is not isolated yet.'),
            ),
            $this->service(PendingMigrations::class),
        ));

        $this->assertSame(Command::FAILURE, $this->quietly($owing, self::ADDRESS));
        $this->assertSame('', $owing->getDisplay());
        $this->assertStringContainsString('cannot hold another organization yet', $owing->getErrorOutput());
        $this->assertStringContainsString("bank is not isolated yet.\nimage is not", $owing->getErrorOutput());

        $silentInput = $this->tester();
        $this->assertSame(Command::INVALID, $this->quietly($silentInput, '  '));
        $this->assertStringContainsString('held no email', $silentInput->getErrorOutput());

        $noAddress = $this->tester();
        $this->assertSame(Command::FAILURE, $this->quietly($noAddress, 'not-an-address'));
        $this->assertStringContainsString('Could not provision', $noAddress->getErrorOutput());
    }

    private function quietly(CommandTester $tester, string $address): int
    {
        $tester->setInputs([$address]);

        return $tester->execute(['name' => 'Other Corp', '--administrator-from-stdin' => true], [
            'interactive' => false,
            'verbosity' => OutputInterface::VERBOSITY_QUIET,
            'capture_stderr_separately' => true,
        ]);
    }

    private function resendOfTheInvitation(): string
    {
        $line = $this->owner->fetchOne(
            "SELECT 'iam:invitation:resend ' || id || ' --organization=' || organization_id FROM iam_invitation",
        );
        $this->assertIsString($line);

        return "\n" . $line . "\n";
    }

    private function console(InputStream|string $input, string ...$arguments): Process
    {
        return new Process(
            [PHP_BINARY, 'bin/console', 'organization:provision', ...\array_values($arguments)],
            \dirname(__DIR__, 3),
            ['APP_ENV' => 'test'],
            $input,
            60,
        );
    }

    private function tester(?FirstAdministrator $firstAdministrator = null): CommandTester
    {
        return new CommandTester(new ProvisionOrganizationCommand(
            SettledProvisioning::over(self::getContainer(), firstAdministrator: $firstAdministrator),
            $this->service(PendingMigrations::class),
        ));
    }

    /**
     * @return list<mixed>
     */
    private function invited(): array
    {
        return $this->owner->fetchFirstColumn('SELECT address FROM iam_invitation');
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
