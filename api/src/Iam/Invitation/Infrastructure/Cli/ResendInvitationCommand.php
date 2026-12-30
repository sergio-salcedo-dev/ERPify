<?php

declare(strict_types=1);

namespace Erpify\Iam\Invitation\Infrastructure\Cli;

use Erpify\Iam\Invitation\Application\IssuedInvitation;
use Erpify\Iam\Invitation\Application\ResendInvitation;
use Erpify\Shared\Console\Infrastructure\FailureReport;
use Erpify\Shared\Console\Infrastructure\LostConnection;
use Erpify\Shared\Console\Infrastructure\ThrowableSummary;
use Erpify\Shared\Tenancy\Infrastructure\Console\OrganizationOption;
use Override;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * Re-sends a live invitation with a fresh token, invalidating the previous one. A thin adapter over
 * {@see ResendInvitation}.
 *
 * **The raw accept token is printed only when it is needed or asked for**, on the same reasoning as
 * {@see CreateInvitationCommand}: stdout keeps the whole credential in scrollback, shell history and the logs
 * of whatever ran the command. A failed send prints it regardless — a resend whose email did not get out
 * leaves out-of-band hand-over as the only remaining route, and the previous link is already dead. Under
 * `--quiet` it is not printed even then, as there.
 */
#[AsCommand(
    name: 'iam:invitation:resend',
    description: 'Re-send a live invitation with a fresh token (invalidates the previous link)',
)]
final class ResendInvitationCommand extends Command
{
    /** The previous link is dead and the new one reached nobody. */
    public const int MAIL_NOT_SENT = 3;

    public function __construct(private readonly ResendInvitation $resendInvitation)
    {
        parent::__construct();
    }

    #[Override]
    protected function configure(): void
    {
        $this->getDefinition()->addOption(OrganizationOption::definition());
        $this
            ->addArgument('invitationId', InputArgument::REQUIRED, 'The invitation id (UUID)')
            ->addOption(
                'show-token',
                null,
                InputOption::VALUE_NONE,
                'Print the raw accept token even when the invitation email got out',
            )
        ;
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $invitationId = $input->getArgument('invitationId');

        if (!\is_string($invitationId)) {
            FailureReport::say($io, 'The invitation id argument is required.');

            return Command::INVALID;
        }

        try {
            $issued = $this->resendInvitation->resend($invitationId);
        } catch (Throwable $throwable) {
            FailureReport::say($io, LostConnection::leftTheOutcomeUnknown($throwable)
                ? 'The connection to the database was lost: the previous link may be dead, and no email was sent. Run '
                . 'it again.'
                : \sprintf('Could not resend the invitation: %s', ThrowableSummary::of($throwable)));

            return Command::FAILURE;
        }

        return $this->report($input, $io, $issued, $invitationId);
    }

    private function report(
        InputInterface $input,
        SymfonyStyle $io,
        IssuedInvitation $issued,
        string $invitationId,
    ): int {
        if ($issued->mailerAccepted) {
            $io->success(\sprintf('Invitation %s re-tokenised.', $invitationId));

            if (true === $input->getOption('show-token')) {
                $io->writeln($issued->acceptToken);
            }

            return Command::SUCCESS;
        }

        FailureReport::say(
            $io,
            'The invitation email could not be sent, and the previous link is already dead. Run it again once mail '
            . "works; until then, without --quiet, it prints the new link's token to hand over.",
        );
        $io->writeln($issued->acceptToken);

        return self::MAIL_NOT_SENT;
    }
}
