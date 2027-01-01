<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Cli;

use Erpify\Iam\Identity\Application\ChangeUserStatus;
use Erpify\Iam\Identity\Domain\Exception\LastActiveAdministratorProtected;
use Erpify\Shared\Console\Infrastructure\FailureReport;
use Erpify\Shared\Console\Infrastructure\LostConnection;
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
 * {@see ChangeUserStatus::suspend()} for the operator of the host: a restored backup lets somebody back in whom their
 * organization had suspended, and they have to be out before the application is opened. It asks no question, because
 * any administrator can reinstate them.
 *
 * The person is named by the account id and never by an address, which the process list would show.
 *
 * Exit codes: `0` suspended; `1` it failed, and it says whether nothing was changed or that is not known; `2` there is
 * nobody to suspend there, they are suspended already, or they are the only administrator who can work.
 */
#[AsCommand(
    name: 'identity:membership:suspend',
    description: 'Suspend a person in the organization named, and end their sessions there',
)]
final class SuspendMembershipCommand extends Command
{
    public function __construct(private readonly ChangeUserStatus $changeUserStatus)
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
            $this->changeUserStatus->suspend($userId);
        } catch (Throwable $throwable) {
            [$exitCode, $why] = $this->whyNot($throwable);
            FailureReport::say($io, $why);

            return $exitCode;
        }

        $io->success(
            'The person is suspended in that organization, whatever session they have open, and in no other. An '
            . 'administrator of it can reinstate them.',
        );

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
            LostConnection::leftTheOutcomeUnknown($throwable) => [
                Command::FAILURE,
                'The connection to the database was lost and the person may be suspended. Run it again: it suspends '
                . 'them or says that they are suspended already.',
            ],
            default => [
                Command::FAILURE,
                \sprintf('It failed and nothing was changed: %s', ThrowableSummary::of($throwable)),
            ],
        };
    }
}
