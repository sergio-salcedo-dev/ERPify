<?php

declare(strict_types=1);

namespace Erpify\Shared\Persistence\Infrastructure\Cli;

use Erpify\Shared\Persistence\Infrastructure\Role\RuntimeRoleInspector;
use Override;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Refuses to let a process boot on a database role the row-level security policies do not hold. Connected as the
 * owner everything works and every policy is ignored, so nothing else would say it.
 */
#[AsCommand(
    name: 'database:roles:assert',
    description: 'Fail unless the application connects as a role the row-level security policies apply to',
)]
final class AssertRuntimeRoleCommand extends Command
{
    public function __construct(private readonly RuntimeRoleInspector $inspector)
    {
        parent::__construct();
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $problems = $this->inspector->problems();

        if ([] !== $problems) {
            $io->error(\sprintf(
                'Row-level security would not apply: the role DATABASE_URL connects as %s.',
                \implode(', ', $problems),
            ));

            return Command::FAILURE;
        }

        $io->success('The application connects as a role the row-level security policies apply to.');

        return Command::SUCCESS;
    }
}
