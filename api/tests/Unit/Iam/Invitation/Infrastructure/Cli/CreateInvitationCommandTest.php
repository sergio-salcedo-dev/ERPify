<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Invitation\Infrastructure\Cli;

use Erpify\Iam\Invitation\Application\SendInvitation;
use Erpify\Iam\Invitation\Infrastructure\Cli\CreateInvitationCommand;
use Erpify\Shared\Access\Domain\Role;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Console\Infrastructure\FailureReport;
use Erpify\Shared\Console\Infrastructure\OperatorAddress;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Unit\Iam\Invitation\Application\InMemoryInvitationRepository;
use Erpify\Tests\Unit\Iam\Invitation\Application\InvitationActs;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The command's only decision: whether the raw accept token reaches stdout. It is a credential, and stdout is
 * scrollback, shell history and the log of whatever ran the command — so the default is silence, `--show-token`
 * is the deliberate opt-in, and a send the mailer refused prints it regardless because out-of-band hand-over is
 * then the invitee's only route to the link.
 *
 * Driven over the real {@see SendInvitation} with in-memory collaborators rather than a mocked use case: the
 * use case is `final readonly`, and the branch under test reads a value it produces.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(FailureReport::class)]
#[CoversClass(OperatorAddress::class)]
#[CoversClass(CreateInvitationCommand::class)]
final class CreateInvitationCommandTest extends TestCase
{
    private const string NOW = '2026-07-13T10:00:00+00:00';

    private const string EMAIL = 'newbie@erpify.test';

    protected function setUp(): void
    {
        parent::setUp();
        SystemClock::set(FixedClock::at(self::NOW));
    }

    #[Test]
    public function itKeepsTheTokenOffStdoutWhenTheMailerAcceptedTheSend(): void
    {
        [$tester, $emailSender] = $this->invite(mailerFails: false, showToken: false);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringNotContainsString($emailSender->capturedToken(), $tester->getDisplay());
        // Both halves separately: a regression printing only the secret would slip past a whole-token check,
        // and the secret is the half a database reader cannot obtain.
        $this->assertStringNotContainsString($emailSender->capturedSecret(), $tester->getDisplay());
    }

    #[Test]
    public function itPrintsTheTokenWhenAskedEvenThoughTheMailerAcceptedTheSend(): void
    {
        [$tester, $emailSender] = $this->invite(mailerFails: false, showToken: true);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString($emailSender->capturedToken(), $tester->getDisplay());
    }

    #[Test]
    public function itPrintsTheTokenAndSaysWhyWhenTheMailerRefusedTheSend(): void
    {
        [$tester, $emailSender] = $this->invite(mailerFails: true, showToken: false);

        // An exit of its own: the invitation committed and is live, and nobody has been told of it.
        $this->assertSame(CreateInvitationCommand::MAIL_NOT_SENT, $tester->getStatusCode());
        $this->assertStringContainsString($emailSender->capturedToken(), $tester->getDisplay());
        $this->assertStringContainsString('could not be sent', $tester->getDisplay());
    }

    #[Test]
    public function itStillPrintsTheTokenOnARefusedSendWhenTheFlagIsAlsoSet(): void
    {
        [$tester, $emailSender] = $this->invite(mailerFails: true, showToken: true);

        $this->assertSame(CreateInvitationCommand::MAIL_NOT_SENT, $tester->getStatusCode());
        $this->assertStringContainsString($emailSender->capturedToken(), $tester->getDisplay());
        $this->assertStringContainsString('could not be sent', $tester->getDisplay());
    }

    /** A log keeps what a script writes to its error output, so what is said there is how to go on and not the token. */
    #[Test]
    public function underQuietARefusedSendIsSaidOnTheErrorOutputWithoutTheToken(): void
    {
        [$tester, $emailSender] = $this->invite(
            mailerFails: true,
            showToken: false,
            verbosity: OutputInterface::VERBOSITY_QUIET,
        );

        $this->assertSame(CreateInvitationCommand::MAIL_NOT_SENT, $tester->getStatusCode());
        $this->assertSame('', $tester->getDisplay());
        $this->assertStringContainsString('could not be sent', $tester->getErrorOutput());
        $this->assertStringContainsString(
            'iam:invitation:resend ' . \strstr($emailSender->capturedToken(), '.', true),
            $tester->getErrorOutput(),
        );
        $this->assertStringNotContainsString($emailSender->capturedSecret(), $tester->getErrorOutput());
    }

    /**
     * @param array<string, mixed> $given
     * @param list<string>         $typed
     */
    #[Test]
    #[DataProvider('provideTheAddressNeedNotBeAnArgumentCases')]
    public function theAddressNeedNotBeAnArgument(array $given, array $typed, bool $terminal): void
    {
        $invitations = new InMemoryInvitationRepository();
        $tester = $this->tester(CapturingInvitationEmailSender::accepting(), $invitations);
        $tester->setInputs($typed);

        $tester->execute($given, ['interactive' => $terminal]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertCount(1, $invitations->saved);
        $this->assertSame(self::EMAIL, $invitations->saved[0]->address());
        $this->assertSame([Role::ADMIN], $invitations->saved[0]->roles());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, list<string>, bool}>
     */
    public static function provideTheAddressNeedNotBeAnArgumentCases(): iterable
    {
        yield 'typed at the terminal' => [['--role' => ['ADMIN']], [self::EMAIL, 'yes'], true];
        yield 'piped in' => [['--role' => ['ADMIN'], '--email-from-stdin' => true], [self::EMAIL], false];
    }

    /**
     * @param array<string, mixed> $given
     * @param list<string>         $typed
     */
    #[Test]
    #[DataProvider('provideNobodyIsInvitedWithoutOneAddressCases')]
    public function nobodyIsInvitedWithoutOneAddress(array $given, array $typed, bool $terminal): void
    {
        $invitations = new InMemoryInvitationRepository();
        $tester = $this->tester(CapturingInvitationEmailSender::accepting(), $invitations);
        $tester->setInputs($typed);

        $tester->execute($given, ['interactive' => $terminal]);

        $this->assertSame(Command::INVALID, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertSame([], $invitations->saved);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, list<string>, bool}>
     */
    public static function provideNobodyIsInvitedWithoutOneAddressCases(): iterable
    {
        yield 'not confirmed' => [[], [self::EMAIL, 'no'], true];
        yield 'nothing typed' => [[], [''], true];
        yield 'no terminal' => [[], [self::EMAIL], false];
        yield 'an empty line piped in' => [['--email-from-stdin' => true], [' '], false];
        yield 'given twice' => [['email' => self::EMAIL, '--email-from-stdin' => true], [self::EMAIL], false];
    }

    /**
     * @return array{CommandTester, CapturingInvitationEmailSender}
     */
    private function invite(
        bool $mailerFails,
        bool $showToken,
        int $verbosity = OutputInterface::VERBOSITY_NORMAL,
    ): array {
        $emailSender = $mailerFails
            ? CapturingInvitationEmailSender::refusing()
            : CapturingInvitationEmailSender::accepting();

        $tester = $this->tester($emailSender, new InMemoryInvitationRepository());
        $tester->execute(['email' => self::EMAIL, 'roles' => [], '--show-token' => $showToken], [
            'verbosity' => $verbosity,
            'capture_stderr_separately' => true,
        ]);

        return [$tester, $emailSender];
    }

    private function tester(
        CapturingInvitationEmailSender $emailSender,
        InMemoryInvitationRepository $invitations,
    ): CommandTester {
        return new CommandTester(new CreateInvitationCommand(InvitationActs::send($invitations, $emailSender)));
    }
}
