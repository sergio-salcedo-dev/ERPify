<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Cli;

use Erpify\Iam\Identity\Application\ResetSecondFactor;
use Erpify\Iam\Identity\Domain\Email;
use Erpify\Iam\Identity\Domain\Exception\SecondFactorNotEnrolled;
use Erpify\Iam\Identity\Domain\Repository\TotpFactorRepository;
use Erpify\Iam\Identity\Domain\Repository\UserRepository;
use Erpify\Shared\Console\Infrastructure\ConfirmedErasureCommand;
use Erpify\Shared\Console\Infrastructure\ThrowableSummary;
use Override;
use SensitiveParameter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * Resets an identity's second factor from the console, for the installation whose last administrator is the one who
 * lost both the authenticator and every recovery code, so no administrator is left to reset it through the
 * back-office. It runs {@see ResetSecondFactor} as the `system` actor: the factor's row and key go, every session of
 * the identity is revoked, `SECOND_FACTOR_RESET` is recorded, and the owner — and, for an administrator account, every
 * other active administrator — is mailed after the commit.
 *
 * **It reads no secret, from argv or from a prompt.** The operator already holds root on the host, so a password asked
 * here would protect nothing; the command converts a power exercised as unattributable raw SQL into one that is named,
 * tested and recorded, and it is governance rather than continuity: its act is attributed to the process, never to a
 * person, and it is never the customer's own recovery path (ADR `administrative-recovery-channel.md` D5). The identity
 * is named by its email address, which the operator provisioned; the address is a person's, so the method holding it
 * marks it sensitive, and the console's error records keep only the command's name
 * (`ConsoleCommandRedactionProcessor`).
 *
 * The reset irreversibly destroys the factor's key, so the run takes the erasure commands' confirmation sequence
 * ({@see ConfirmedErasureCommand}): `--dry-run` reports the target and changes nothing, `--force` skips the question,
 * and a run that cannot be asked is refused. Exit codes: `0` reset, the no-op asked for, or nothing to reset (the
 * identity holds no enabled factor); `1` the reset was attempted and failed; `2` nothing was attempted and the command
 * line needs fixing — an address naming no identity, or a confirmation this run could not put.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the console's own types plus the three ports of one lookup and one
 *                                                   act
 */
#[AsCommand(
    name: 'identity:second-factor:reset',
    description: "Reset an identity's two-step verification and end its sessions (last-administrator recovery)",
)]
final class ResetSecondFactorCommand extends ConfirmedErasureCommand
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly TotpFactorRepository $factors,
        private readonly ResetSecondFactor $resetSecondFactor,
    ) {
        parent::__construct();
    }

    #[Override]
    protected function configure(): void
    {
        $this
            ->addArgument('email', InputArgument::REQUIRED, 'The email address of the identity to reset')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Report the target without changing anything')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Skip the confirmation prompt')
            ->setHelp(<<<'HELP'
                The <info>%command.name%</info> command deletes an identity's second factor and its recovery codes,
                destroys the key that sealed it, and ends every session of the identity, which then signs in with its
                password alone and may enrol again. It records <comment>SECOND_FACTOR_RESET</comment> as the
                <comment>system</comment> actor and mails the owner; for an administrator account, every other active
                administrator too. It asks for no password: use it when no other administrator can reset the factor.

                Exit codes: <comment>0</comment> reset, the no-op you asked for, or nothing to reset;
                <comment>1</comment> the reset was attempted and failed; <comment>2</comment> nothing was attempted
                and the command line needs fixing — an address naming no identity, or a confirmation this run could
                not put. A run that cannot be asked needs <comment>--force</comment>.

                  <info>php %command.full_name% <email> --dry-run</info>
                  <info>php %command.full_name% <email></info>
                  <info>php %command.full_name% <email> --force</info>
                HELP)
        ;
    }

    #[Override]
    protected function confirmationQuestion(): string
    {
        return "Reset this identity's two-step verification? Its factor, its recovery codes and the key that sealed"
            . ' them are destroyed, and every session of the identity is ended.';
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $email = $input->getArgument('email');

        if (!\is_string($email)) {
            $io->error('The email argument is required.');

            return Command::INVALID;
        }

        return $this->resetAndReport($io, $input, $email);
    }

    private function resetAndReport(SymfonyStyle $io, InputInterface $input, #[SensitiveParameter] string $email): int
    {
        try {
            $address = Email::tryFrom($email);
            $userId = null === $address ? null : $this->users->findByEmail($address)?->getId();
            $enabled = null !== $userId && $this->factors->hasEnabledFactor($userId);
        } catch (Throwable $throwable) {
            $io->error(\sprintf('Could not read the identity: %s', ThrowableSummary::of($throwable)));

            return Command::FAILURE;
        }

        if (null === $userId) {
            $io->error('No identity holds that email address.');

            return Command::INVALID;
        }

        $io->writeln(\sprintf('Identity %s: second factor %s.', $userId, $enabled ? 'enabled' : 'not enabled'));

        if (!$enabled) {
            $io->warning('Nothing to reset: the identity holds no enabled second factor.');

            return Command::SUCCESS;
        }

        return $this->preflight($io, $input) ?? $this->runReset($io, $userId);
    }

    private function runReset(SymfonyStyle $io, string $userId): int
    {
        try {
            $this->resetSecondFactor->run($userId);
        } catch (SecondFactorNotEnrolled) {
            $io->warning('Nothing to reset: the second factor was removed while this command ran.');

            return Command::SUCCESS;
        } catch (Throwable $throwable) {
            $io->error(\sprintf('The reset failed: %s', ThrowableSummary::of($throwable)));

            return Command::FAILURE;
        }

        $io->success(\sprintf('Reset the second factor of identity %s and ended its sessions.', $userId));

        return Command::SUCCESS;
    }
}
