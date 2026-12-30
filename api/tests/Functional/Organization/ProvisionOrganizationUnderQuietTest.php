<?php

declare(strict_types=1);

namespace Erpify\Tests\Functional\Organization;

use Erpify\Organization\Organization\Application\FirstAdministrator;
use Erpify\Organization\Organization\Infrastructure\Cli\ProvisionOrganizationCommand;
use Erpify\Shared\Persistence\Infrastructure\Migration\PendingMigrations;
use Erpify\Tests\Double\Tenancy\FixedIsolationDebts;
use Erpify\Tests\Functional\ResolvesContainerServices;
use Erpify\Tests\Functional\SeatsAnOrganization;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * What a script that silenced the command is still left with, because nobody will see it anywhere else.
 *
 * @internal
 */
#[CoversClass(ProvisionOrganizationCommand::class)]
final class ProvisionOrganizationUnderQuietTest extends KernelTestCase
{
    use ProvisionsFromTheConsole;
    use ResolvesContainerServices;
    use SeatsAnOrganization;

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

    /** Nothing lists the id later, so whoever scripts it is left with the line whatever they silenced. */
    #[Test]
    public function underQuietTheCommandThatSendsItAgainIsThePrintedAnswer(): void
    {
        $this->seatOrganization();
        $tester = $this->tester();

        $this->assertSame(Command::SUCCESS, $this->quietly($tester, self::ADDRESS));
        $this->assertSame($this->resendOfTheInvitation(), "\n" . $tester->getDisplay());
        $this->assertSame('', $tester->getErrorOutput());
    }

    /** The server ends the session while it commits, as a restart or a cut network does, and no answer comes back. */
    #[Test]
    public function aConnectionLostWhileItCommitsIsNotSaidToHaveCreatedNothing(): void
    {
        $this->seatOrganization();
        $this->owner->executeStatement(<<<'SQL'
            CREATE FUNCTION end_the_session() RETURNS trigger LANGUAGE plpgsql SECURITY DEFINER AS $$
            BEGIN PERFORM pg_terminate_backend(pg_backend_pid()); RETURN NULL; END $$
            SQL);
        $this->owner->executeStatement(
            'CREATE CONSTRAINT TRIGGER ends_the_session AFTER INSERT ON organization DEFERRABLE INITIALLY DEFERRED '
            . 'FOR EACH ROW EXECUTE FUNCTION end_the_session()',
        );
        $tester = $this->tester();

        try {
            $exit = $this->quietly($tester, self::ADDRESS);
        } finally {
            $this->owner->executeStatement('DROP TRIGGER ends_the_session ON organization');
            $this->owner->executeStatement('DROP FUNCTION end_the_session()');
        }

        $this->assertSame(Command::FAILURE, $exit);
        $this->assertStringContainsString('the organization may exist', $tester->getErrorOutput());
        $this->assertStringContainsString('Provisioning another organization', $tester->getErrorOutput());
        $this->assertStringNotContainsString('nothing was created', $tester->getErrorOutput());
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
}
