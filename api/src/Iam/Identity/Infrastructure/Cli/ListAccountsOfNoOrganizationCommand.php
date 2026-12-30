<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Cli;

use Erpify\Iam\Identity\Application\AccountsOfNoOrganization;
use Erpify\Shared\Console\Infrastructure\ThrowableSummary;
use Override;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * Lists the accounts no organization has as a member, by id and status and without an address, because each has to be
 * decided one by one. One that is waiting for an answer to an invitation is not listed. `SUCCESS` when there is none,
 * `FAILURE` when there is one, `INVALID` when the read failed.
 */
#[AsCommand(
    name: 'identity:membership:missing',
    description: 'List the accounts that belong to no organization, which no administrator can reach',
)]
final class ListAccountsOfNoOrganizationCommand extends Command
{
    public function __construct(private readonly AccountsOfNoOrganization $accounts)
    {
        parent::__construct();
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $accounts = $this->accounts->all();
        } catch (Throwable $throwable) {
            $io->error([
                'The accounts could not be read, so nothing is known about them. This is not a finding.',
                ThrowableSummary::of($throwable),
            ]);

            return Command::INVALID;
        }

        if ([] === $accounts) {
            $io->success('Every account belongs to an organization.');

            return Command::SUCCESS;
        }

        $io->error(\sprintf('%d account(s) belong to no organization:', \count($accounts)));

        foreach ($accounts as $id => $status) {
            $io->writeln(\sprintf(' * %s  %s', $id, $status->value));
        }

        $io->note([
            'None of them can sign in, and no administrator sees them. Decide each one:',
            'it is of an organization: `identity:membership:grant <id> --organization=<its id> --role=<role>`;',
            'it is of none: `identity:gdpr:erase-subject <id>`.',
            'An INVITED or REVOKED one never had a password and is given to nobody: erase it, or invite its address.',
            'One whose address has a pending invitation is not listed: wait for the answer. It is listed again if the '
                . 'invitation ends without one.',
        ]);

        return Command::FAILURE;
    }
}
