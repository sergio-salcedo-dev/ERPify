<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Invitation\Infrastructure\Cli;

use Erpify\Iam\Invitation\Infrastructure\Cli\ResendInvitationCommand;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Shared\Console\Infrastructure\FailureReport;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Unit\Iam\Invitation\Application\InMemoryInvitationRepository;
use Erpify\Tests\Unit\Iam\Invitation\Application\InvitationActs;
use Erpify\Tests\Unit\Iam\Invitation\Domain\Entity\Mother\InvitationMother;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The resend command makes the same decision about the raw accept token as its create sibling, and needs its
 * own coverage rather than inheriting it: nothing in the suite would otherwise go red if this command alone
 * printed unconditionally.
 *
 * A refused send matters more here than on create, because a resend has already invalidated the previous
 * digest — the invitee's old link is dead whether or not the new one was delivered.
 *
 * @internal
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects")
 */
#[CoversClass(FailureReport::class)]
#[CoversClass(ResendInvitationCommand::class)]
final class ResendInvitationCommandTest extends TestCase
{
    private const string NOW = '2026-07-13T10:00:00+00:00';

    protected function setUp(): void
    {
        parent::setUp();
        SystemClock::set(FixedClock::at(self::NOW));
    }

    #[Test]
    public function itKeepsTheTokenOffStdoutWhenTheMailerAcceptedTheSend(): void
    {
        [$tester, $emailSender] = $this->resend(mailerFails: false, showToken: false);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringNotContainsString($emailSender->capturedToken(), $tester->getDisplay());
        $this->assertStringNotContainsString($emailSender->capturedSecret(), $tester->getDisplay());
    }

    #[Test]
    public function itPrintsTheTokenWhenAskedEvenThoughTheMailerAcceptedTheSend(): void
    {
        [$tester, $emailSender] = $this->resend(mailerFails: false, showToken: true);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString($emailSender->capturedToken(), $tester->getDisplay());
    }

    #[Test]
    public function itPrintsTheTokenAndSaysWhyWhenTheMailerRefusedTheSend(): void
    {
        [$tester, $emailSender] = $this->resend(mailerFails: true, showToken: false);

        $this->assertSame(ResendInvitationCommand::MAIL_NOT_SENT, $tester->getStatusCode());
        $this->assertStringContainsString($emailSender->capturedToken(), $tester->getDisplay());
        $this->assertStringContainsString('could not be sent', $tester->getDisplay());
    }

    #[Test]
    public function itStillPrintsTheTokenOnARefusedSendWhenTheFlagIsAlsoSet(): void
    {
        [$tester, $emailSender] = $this->resend(mailerFails: true, showToken: true);

        $this->assertSame(ResendInvitationCommand::MAIL_NOT_SENT, $tester->getStatusCode());
        $this->assertStringContainsString($emailSender->capturedToken(), $tester->getDisplay());
        $this->assertStringContainsString('could not be sent', $tester->getDisplay());
    }

    /** The link in the invitee's hands stopped working, and nobody watching a script would know. */
    #[Test]
    public function underQuietARefusedSendIsSaidOnTheErrorOutputWithoutTheToken(): void
    {
        [$tester, $emailSender] = $this->resend(
            mailerFails: true,
            showToken: false,
            verbosity: OutputInterface::VERBOSITY_QUIET,
        );

        $this->assertSame(ResendInvitationCommand::MAIL_NOT_SENT, $tester->getStatusCode());
        $this->assertSame('', $tester->getDisplay());
        $this->assertStringContainsString('previous link', $tester->getErrorOutput());
        $this->assertStringNotContainsString($emailSender->capturedSecret(), $tester->getErrorOutput());
    }

    /**
     * @return array{CommandTester, CapturingInvitationEmailSender}
     */
    private function resend(
        bool $mailerFails,
        bool $showToken,
        int $verbosity = OutputInterface::VERBOSITY_NORMAL,
    ): array {
        $emailSender = $mailerFails
            ? CapturingInvitationEmailSender::refusing()
            : CapturingInvitationEmailSender::accepting();

        $command = new ResendInvitationCommand(
            InvitationActs::resend(new InMemoryInvitationRepository(InvitationMother::pending()), $emailSender),
        );

        $tester = new CommandTester($command);
        $tester->execute(['invitationId' => InvitationMother::DEFAULT_ID, '--show-token' => $showToken], [
            'verbosity' => $verbosity,
            'capture_stderr_separately' => true,
        ]);

        return [$tester, $emailSender];
    }
}
