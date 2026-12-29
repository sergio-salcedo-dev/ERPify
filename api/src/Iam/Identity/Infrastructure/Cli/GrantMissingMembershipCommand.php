<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Cli;

use Erpify\Iam\Identity\Application\GiveAccountToOrganization;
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
 * Gives an account of no organization to the one named. The option is asked for even where the
 * installation has a single organization: the run is what decides whose administrators see a person, so it never has a
 * default.
 */
#[AsCommand(
    name: 'identity:membership:grant',
    description: 'Make an account that belongs to no organization a member of the one named',
)]
final class GrantMissingMembershipCommand extends Command
{
    public function __construct(private readonly GiveAccountToOrganization $giveAccount)
    {
        parent::__construct();
    }

    #[Override]
    protected function configure(): void
    {
        $this->getDefinition()->addOption(OrganizationOption::definition());
        $this->addArgument('userId', InputArgument::REQUIRED, 'The account id (UUID)');
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $userId = $input->getArgument('userId');

        if (!\is_string($userId) || null === $input->getOption(OrganizationOption::NAME)) {
            $io->error(\sprintf('Name the account and its organization (--%s=<id>).', OrganizationOption::NAME));

            return Command::INVALID;
        }

        try {
            $this->giveAccount->give($userId);
        } catch (Throwable $throwable) {
            $io->error(\sprintf('The account was not given: %s', ThrowableSummary::of($throwable)));

            return Command::FAILURE;
        }

        $io->success('The account is a member of the organization named. Its roles and status are unchanged.');

        return Command::SUCCESS;
    }
}
