<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Cli;

use Erpify\Iam\Identity\Application\GiveAccountToOrganization;
use Erpify\Shared\Access\Domain\Role;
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
 * Gives an account of no organization to the one named. The option is asked for even where the
 * installation has a single organization: the run is what decides whose administrators see a person, so it never has a
 * default. The roles are asked for the same way: an account of no organization holds none.
 */
#[AsCommand(
    name: 'identity:membership:grant',
    description: 'Make an account that belongs to no organization a member of the one named',
)]
final class GrantMissingMembershipCommand extends Command
{
    private const string ROLE = 'role';

    public function __construct(private readonly GiveAccountToOrganization $giveAccount)
    {
        parent::__construct();
    }

    #[Override]
    protected function configure(): void
    {
        $this->getDefinition()->addOption(OrganizationOption::definition());
        $this->addArgument('userId', InputArgument::REQUIRED, 'The account id (UUID)');
        $this->addOption(
            self::ROLE,
            null,
            InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
            'A role to hold there; repeat for several: ' . \implode(', ', \array_column(Role::cases(), 'value')),
        );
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

        $roles = $this->rolesNamed($input);

        if ([] === $roles) {
            $io->error(\sprintf('Name at least one role the installation has (--%s=<role>).', self::ROLE));

            return Command::INVALID;
        }

        return $this->give($io, $userId, ...$roles);
    }

    private function give(SymfonyStyle $io, string $userId, Role ...$roles): int
    {
        try {
            $this->giveAccount->give($userId, ...$roles);
        } catch (Throwable $throwable) {
            $io->error(\sprintf('The account was not given: %s', ThrowableSummary::of($throwable)));

            return Command::FAILURE;
        }

        $io->success(
            'The account is a member of the organization named. It holds the roles named, there and nowhere else.',
        );

        return Command::SUCCESS;
    }

    /**
     * @return list<Role> none when any of the names given is no role, so a mistyped one never grants the rest
     */
    private function rolesNamed(InputInterface $input): array
    {
        $names = $input->getOption(self::ROLE);
        $roles = [];

        foreach (\is_array($names) ? $names : [] as $name) {
            $role = \is_string($name) ? Role::tryFrom($name) : null;

            if (null === $role) {
                return [];
            }

            $roles[] = $role;
        }

        return $roles;
    }
}
