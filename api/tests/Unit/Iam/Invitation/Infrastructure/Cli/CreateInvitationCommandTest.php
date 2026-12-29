<?php

declare(strict_types=1);

namespace Erpify\Tests\Unit\Iam\Invitation\Infrastructure\Cli;

use Erpify\Iam\Invitation\Application\SendInvitation;
use Erpify\Iam\Invitation\Infrastructure\Cli\CreateInvitationCommand;
use Erpify\Shared\Clock\Domain\SystemClock;
use Erpify\Tests\Double\Clock\FixedClock;
use Erpify\Tests\Unit\Iam\Invitation\Application\InMemoryInvitationRepository;
use Erpify\Tests\Unit\Iam\Invitation\Application\InvitationActs;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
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

        // Exit 0 is the contract, not an oversight: the invitation committed and is live. Failing here would
        // report a rollback that did not happen.
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString($emailSender->capturedToken(), $tester->getDisplay());
        $this->assertStringContainsString('could not be sent', $tester->getDisplay());
    }

    #[Test]
    public function itStillPrintsTheTokenOnARefusedSendWhenTheFlagIsAlsoSet(): void
    {
        [$tester, $emailSender] = $this->invite(mailerFails: true, showToken: true);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertStringContainsString($emailSender->capturedToken(), $tester->getDisplay());
        $this->assertStringContainsString('could not be sent', $tester->getDisplay());
    }

    /**
     * @return array{CommandTester, CapturingInvitationEmailSender}
     */
    private function invite(bool $mailerFails, bool $showToken): array
    {
        $emailSender = $mailerFails
            ? CapturingInvitationEmailSender::refusing()
            : CapturingInvitationEmailSender::accepting();

        $command = new CreateInvitationCommand(
            InvitationActs::send(new InMemoryInvitationRepository(), $emailSender),
        );

        $tester = new CommandTester($command);
        $tester->execute(['email' => self::EMAIL, 'roles' => [], '--show-token' => $showToken]);

        return [$tester, $emailSender];
    }
}
