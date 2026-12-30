<?php

declare(strict_types=1);

namespace Erpify\Iam\Invitation\Infrastructure\Cli;

use Erpify\Iam\Invitation\Application\RevokeInvitation;
use Erpify\Shared\Console\Infrastructure\FailureReport;
use Erpify\Shared\Console\Infrastructure\ThrowableSummary;
use Erpify\Shared\Tenancy\Infrastructure\Console\OrganizationOption;
use Override;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * Takes a live invitation back by id: its link stops working at once, the row leaves the register, and the address and
 * the roles it carried are gone. No account is touched, because an invitation creates none, and the address can be
 * invited again. A thin adapter over {@see RevokeInvitation}.
 */
#[AsCommand(
    name: 'iam:invitation:revoke',
    description: 'Revoke a live invitation: its link stops working and its address can be invited again',
)]
final class RevokeInvitationCommand extends Command
{
    public function __construct(private readonly RevokeInvitation $revokeInvitation)
    {
        parent::__construct();
    }

    #[Override]
    protected function configure(): void
    {
        $this->getDefinition()->addOption(OrganizationOption::definition());
        $this->addArgument('invitationId', InputArgument::REQUIRED, 'The invitation id (UUID)');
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
            $this->revokeInvitation->revoke($invitationId);
        } catch (Throwable $throwable) {
            FailureReport::say($io, \sprintf('Could not revoke the invitation: %s', ThrowableSummary::of($throwable)));

            return Command::FAILURE;
        }

        $io->success(\sprintf('Invitation %s revoked.', $invitationId));

        return Command::SUCCESS;
    }
}
