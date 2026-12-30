<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Cli;

use Erpify\Iam\Identity\Application\RemoveFromOrganization;
use Erpify\Iam\Identity\Domain\Exception\AdministratorRemovalRequiresDemotion;
use Erpify\Iam\Identity\Domain\Exception\UserNotFound;
use Erpify\Shared\Console\Infrastructure\ConfirmedErasureCommand;
use Erpify\Shared\Console\Infrastructure\ThrowableSummary;
use Erpify\Shared\Tenancy\Infrastructure\Console\OrganizationOption;
use Erpify\Shared\Uuid\Domain\InvalidUuidException;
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
 * {@see RemoveFromOrganization} for the operator: a removal too large for the time a request has, and the repair of one
 * that left rows behind. The organization is asked for even where there is a single one, because the run decides whose
 * rows stop naming a person.
 *
 * Exit codes: `0` removed, or the no-op asked for; `1` the removal failed and nothing was changed; `2` nothing was
 * attempted, or there is nothing of the person in the organization, or they administer it.
 */
#[AsCommand(
    name: 'identity:membership:remove',
    description: 'Remove a person from the organization named, and erase their account when no other one has them',
)]
final class RemoveMembershipCommand extends ConfirmedErasureCommand
{
    public function __construct(private readonly RemoveFromOrganization $removeFromOrganization)
    {
        parent::__construct();
    }

    #[Override]
    protected function configure(): void
    {
        $this->getDefinition()->addOption(OrganizationOption::definition());
        $this
            ->addArgument('userId', InputArgument::REQUIRED, 'The account id (UUID)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Remove nobody')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Skip the confirmation prompt')
        ;
    }

    #[Override]
    protected function confirmationQuestion(): string
    {
        return 'Remove this person from the organization? Their membership, sessions and invitations there go and its '
            . 'rows stop naming them. If no other organization has them, their account is erased too. This cannot be '
            . 'undone.';
    }

    #[Override]
    protected function actVerb(): string
    {
        return 'remove';
    }

    #[Override]
    protected function actPastParticiple(): string
    {
        return 'removed';
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $userId = $input->getArgument('userId');

        if (!\is_string($userId) || null === $input->getOption(OrganizationOption::NAME)) {
            $this->fail($io, \sprintf('Name the account and its organization (--%s=<id>).', OrganizationOption::NAME));

            return Command::INVALID;
        }

        return $this->preflight($io, $input) ?? $this->remove($io, $userId);
    }

    private function remove(SymfonyStyle $io, string $userId): int
    {
        try {
            $end = $this->removeFromOrganization->run($userId);
        } catch (Throwable $throwable) {
            [$exitCode, $why] = $this->whyNot($throwable);
            $this->fail($io, $why);

            return $exitCode;
        }

        $io->success(\sprintf(
            'The person was removed. The rows of the organization no longer name them. %s',
            $end->erasedTheAccount()
                ? 'No other organization had them, so their account was erased.'
                : 'Their account stays, because another organization has them.',
        ));

        return Command::SUCCESS;
    }

    /**
     * @return array{int, string} the exit code, and what is said
     */
    private function whyNot(Throwable $throwable): array
    {
        return match (true) {
            $throwable instanceof UserNotFound => [
                Command::INVALID,
                'Nobody was removed: there is no such account, or no organization has it, or the one named neither has '
                . 'the person nor holds a row that names them. Nothing was recorded.',
            ],
            $throwable instanceof AdministratorRemovalRequiresDemotion,
            $throwable instanceof InvalidUuidException => [
                Command::INVALID,
                \sprintf('Nobody was removed: %s', ThrowableSummary::of($throwable)),
            ],
            default => [
                Command::FAILURE,
                \sprintf('The removal failed and was undone: %s', ThrowableSummary::of($throwable)),
            ],
        };
    }
}
