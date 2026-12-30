<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Cli;

use Erpify\Iam\Identity\Application\ChangeUserRoles;
use Erpify\Iam\Identity\Domain\Exception\LastActiveAdministratorProtected;
use Erpify\Shared\Console\Infrastructure\FailureReport;
use Erpify\Shared\Console\Infrastructure\ThrowableSummary;
use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;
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
 * {@see ChangeUserRoles::demote()} for the operator of the host: somebody administers an organization who should not,
 * and nobody inside it can or will say so. It asks no question, because any administrator can give the role back.
 *
 * The person is named by the account id and never by an address, which the process list would show.
 *
 * Exit codes: `0` demoted; `1` it failed and nothing was changed; `2` there is nobody to demote there, or they are the
 * only administrator who can work.
 */
#[AsCommand(
    name: 'identity:membership:demote',
    description: 'Take the administration of the organization named away from a person',
)]
final class DemoteAdministratorCommand extends Command
{
    public function __construct(private readonly ChangeUserRoles $changeUserRoles)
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
            FailureReport::say(
                $io,
                \sprintf('Name the account and its organization (--%s=<id>).', OrganizationOption::NAME),
            );

            return Command::INVALID;
        }

        try {
            $kept = $this->changeUserRoles->demote($userId);
        } catch (Throwable $throwable) {
            [$exitCode, $why] = $this->whyNot($throwable);
            FailureReport::say($io, $why);

            return $exitCode;
        }

        if (null === $kept) {
            FailureReport::say($io, 'Nothing was changed: the person is not an administrator of that organization.');

            return Command::INVALID;
        }

        $io->success(\sprintf(
            'The person no longer administers that organization and their sessions there ended. They are still '
            . 'a member of it, as %s. identity:membership:remove takes them out.',
            \implode(', ', \array_column($kept, 'value')),
        ));

        return Command::SUCCESS;
    }

    /**
     * @return array{int, string} the exit code, and what is said
     */
    private function whyNot(Throwable $throwable): array
    {
        return match (true) {
            $throwable instanceof LastActiveAdministratorProtected => [
                Command::INVALID,
                'Nothing was changed: no other administrator of that organization can work. Give it one first, with '
                . 'organization:administrator:create.',
            ],
            $throwable instanceof DomainException => [
                Command::INVALID,
                \sprintf('Nothing was changed: %s', ThrowableSummary::of($throwable)),
            ],
            default => [
                Command::FAILURE,
                \sprintf('It failed and nothing was changed: %s', ThrowableSummary::of($throwable)),
            ],
        };
    }
}
