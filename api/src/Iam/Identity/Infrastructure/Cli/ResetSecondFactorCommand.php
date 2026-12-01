<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Cli;

use Erpify\Iam\Identity\Application\LockedFactorConfirmation;
use Erpify\Iam\Identity\Application\ResetSecondFactor;
use Erpify\Iam\Identity\Domain\Email;
use Erpify\Iam\Identity\Domain\Enum\SecondFactorState;
use Erpify\Iam\Identity\Domain\Exception\LockedFactorResetUnconfirmed;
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
 * Resets an identity's second factor from the command line, for the installation whose last administrator is the one
 * who lost both the authenticator and every recovery code, so no administrator is left to reset it from the
 * back-office. It runs {@see ResetSecondFactor} as the `system` actor: the factor's row and key go, every session of
 * the identity is revoked, `SECOND_FACTOR_RESET` is recorded, and the owner — and, for an administrator account, every
 * other active administrator — is mailed after the commit.
 *
 * **It reads no secret, from argv or from a prompt.** The operator already holds root on the host, so a password asked
 * here would protect nothing; the command converts a power exercised as unattributable raw SQL into one that is named,
 * tested and recorded, and it is governance rather than continuity: its act is attributed to the process, never to a
 * person, and it is never the customer's own recovery path (ADR `administrative-recovery-channel.md` D5). The identity
 * is named by its email address, which the operator provisioned; the address is a person's, so every method holding it
 * marks it sensitive, and the console's error records keep only the command's name
 * (`ConsoleCommandRedactionProcessor`).
 *
 * The reset irreversibly destroys the factor's key, so the run takes the erasure commands' confirmation sequence
 * ({@see ConfirmedErasureCommand}), and in the same order: a run that cannot be asked is refused, and the question is
 * put, before anything reads the subject. `--dry-run` is the one path that reads first — it was asked for, and it
 * reports the target and whether its factor is enabled or locked. A locked factor is reset only with
 * `--confirm-locked` (owner, 2026-11-30). Exit codes: `0` reset, the no-op asked for, or nothing to reset; `1` a read
 * or the reset failed; `2` nothing was attempted and the command line needs fixing — an address naming no identity, a
 * locked factor without `--confirm-locked`, or a confirmation this run could not put.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the console's own types plus the three ports of one lookup and one
 *                                                   act, and the refusals that act declares
 */
#[AsCommand(
    name: 'identity:second-factor:reset',
    description: "Reset an identity's two-step verification and end its sessions (last-administrator recovery)",
)]
final class ResetSecondFactorCommand extends ConfirmedErasureCommand
{
    private const string LOCKED_REFUSAL = 'The second factor is locked after repeated wrong codes, so someone else very'
        . ' likely knows the password. Nothing was reset; run again with --confirm-locked to reset it all the same.';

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
            ->addOption('confirm-locked', null, InputOption::VALUE_NONE, 'Reset the factor even if it is locked')
            ->setHelp(<<<'HELP'
                The <info>%command.name%</info> command deletes an identity's second factor and its recovery codes,
                destroys the key that sealed it, and ends every session of the identity, which may then enrol again.
                It records <comment>SECOND_FACTOR_RESET</comment> as the <comment>system</comment> actor and mails
                the owner; for an administrator account, every other active administrator too. It asks for no
                password: use it when no other administrator can reset the factor from the back-office.

                A factor locked after repeated wrong codes means someone else very likely knows the password; it is
                reset only with <comment>--confirm-locked</comment>, and the owner is told to change the password.

                Exit codes: <comment>0</comment> reset, the no-op you asked for, or nothing to reset;
                <comment>1</comment> a read or the reset failed; <comment>2</comment> nothing was attempted and the
                command line needs fixing — an address naming no identity, a locked factor without
                <comment>--confirm-locked</comment>, or a confirmation this run could not put. A run that cannot be
                asked needs <comment>--force</comment>.

                  <info>php %command.full_name% <email> --dry-run</info>
                  <info>php %command.full_name% <email></info>
                  <info>php %command.full_name% <email> --force --confirm-locked</info>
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
    protected function actVerb(): string
    {
        return 'reset';
    }

    #[Override]
    protected function actPastParticiple(): string
    {
        return 'reset';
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

        if (true === $input->getOption('dry-run')) {
            return $this->dryRun($io, $input, $email);
        }

        return $this->preflight($io, $input) ?? $this->resetAndReport($io, $input, $email);
    }

    /**
     * The one path that reads before the preflight: the operator asked for the report, and the preflight then answers
     * the dry run it was given.
     */
    private function dryRun(SymfonyStyle $io, InputInterface $input, #[SensitiveParameter] string $email): int
    {
        try {
            $userId = $this->identityIdOf($email);
            $state = null === $userId ? null : $this->factors->stateOf($userId);
        } catch (Throwable $throwable) {
            $io->error(\sprintf('Could not read the identity: %s', ThrowableSummary::of($throwable)));

            return Command::FAILURE;
        }

        if (!$state instanceof SecondFactorState) {
            $io->error('No identity holds that email address.');

            return Command::INVALID;
        }

        $io->writeln(\sprintf('Identity %s: second factor %s.', $userId, match ($state) {
            SecondFactorState::NotEnabled => 'not enabled',
            SecondFactorState::Enabled => 'enabled',
            SecondFactorState::Locked => 'enabled and LOCKED (needs --confirm-locked)',
        }));

        return $this->preflight($io, $input) ?? Command::SUCCESS;
    }

    private function resetAndReport(SymfonyStyle $io, InputInterface $input, #[SensitiveParameter] string $email): int
    {
        try {
            $userId = $this->identityIdOf($email);
        } catch (Throwable $throwable) {
            $io->error(\sprintf('Could not read the identity: %s', ThrowableSummary::of($throwable)));

            return Command::FAILURE;
        }

        if (null === $userId) {
            $io->error('No identity holds that email address.');

            return Command::INVALID;
        }

        return $this->runReset(
            $io,
            $userId,
            true === $input->getOption('confirm-locked')
                ? LockedFactorConfirmation::Given
                : LockedFactorConfirmation::Withheld,
        );
    }

    private function runReset(SymfonyStyle $io, string $userId, LockedFactorConfirmation $lockedFactor): int
    {
        $status = Command::SUCCESS;
        $reset = false;

        try {
            $this->resetSecondFactor->run($userId, $lockedFactor);
            $reset = true;
        } catch (SecondFactorNotEnrolled) {
            $io->warning('Nothing to reset: the identity holds no enabled second factor.');
        } catch (LockedFactorResetUnconfirmed) {
            $io->error(self::LOCKED_REFUSAL);
            $status = Command::INVALID;
        } catch (Throwable $throwable) {
            $io->error(\sprintf('The reset failed: %s', ThrowableSummary::of($throwable)));
            $status = Command::FAILURE;
        }

        if ($reset) {
            $io->success(\sprintf('Reset the second factor of identity %s and ended its sessions.', $userId));
        }

        return $status;
    }

    private function identityIdOf(#[SensitiveParameter] string $email): ?string
    {
        $address = Email::tryFrom($email);

        return $address instanceof Email ? $this->users->findByEmail($address)?->getId() : null;
    }
}
