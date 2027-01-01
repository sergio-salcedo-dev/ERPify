<?php

declare(strict_types=1);

namespace Erpify\Iam\Identity\Infrastructure\Cli;

use Erpify\Iam\Identity\Application\SecureAccount;
use Erpify\Iam\Identity\Domain\Enum\SecondFactorState;
use Erpify\Iam\Identity\Domain\HashedPassword;
use Erpify\Iam\Identity\Infrastructure\Security\PasswordHasher;
use Erpify\Shared\Console\Infrastructure\ConfirmedErasureCommand;
use Erpify\Shared\Console\Infrastructure\LostConnection;
use Erpify\Shared\Console\Infrastructure\ThrowableSummary;
use Erpify\Shared\ErrorContract\Domain\Exception\DomainException;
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
 * {@see SecureAccount} for the operator of the host, who is told that somebody else is using an account. It asks
 * first, because the owner is signed out too and has to set a new password.
 *
 * The person is named by the account id and never by an address, which the process list would show. Nobody is mailed:
 * the one address there is may be read by the same intruder, and the operator has the owner at hand.
 *
 * Exit codes: `0` secured, or the no-op asked for; `1` it failed, and it says whether nothing was changed or that is
 * not known; `2` nothing was attempted, or there is no such account, or it never had a password.
 *
 * @SuppressWarnings("PHPMD.CouplingBetweenObjects") the console's own types and each refusal it words
 */
#[AsCommand(
    name: 'identity:account:secure',
    description: 'End every session of an account and make its password useless, in every organization at once',
)]
final class SecureAccountCommand extends ConfirmedErasureCommand
{
    private const int RANDOM_BYTES = 32;

    public function __construct(
        private readonly SecureAccount $secureAccount,
        private readonly PasswordHasher $passwordHasher,
    ) {
        parent::__construct();
    }

    #[Override]
    protected function configure(): void
    {
        $this
            ->addArgument('userId', InputArgument::REQUIRED, 'The account id (UUID)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Change nothing')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Skip the confirmation prompt')
        ;
    }

    #[Override]
    protected function confirmationQuestion(): string
    {
        return 'Secure this account? Every session of it ends, in every organization, and its password, the reset '
            . 'links already sent and its recovery secret stop working. Its owner has to set a new password with the '
            . 'forgotten-password link.';
    }

    #[Override]
    protected function actVerb(): string
    {
        return 'secure';
    }

    #[Override]
    protected function actPastParticiple(): string
    {
        return 'secured';
    }

    #[Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $userId = $input->getArgument('userId');

        if (!\is_string($userId)) {
            $this->fail($io, 'Name the account.');

            return Command::INVALID;
        }

        return $this->preflight($io, $input) ?? $this->secure($io, $userId);
    }

    private function secure(SymfonyStyle $io, string $userId): int
    {
        try {
            $secondFactor = $this->secureAccount->run($userId, $this->hashOfAValueNobodyKeeps());
        } catch (Throwable $throwable) {
            [$exitCode, $why] = $this->whyNot($throwable);
            $this->fail($io, $why);

            return $exitCode;
        }

        $io->success(
            'The account is secured: every session of it ended, and its password, its reset links and its recovery '
            . 'secret stopped working. Its owner sets a new password with the forgotten-password link, and needs '
            . 'their mailbox for it: if somebody else reads it, secure the mailbox first.',
        );
        $io->writeln(match ($secondFactor) {
            SecondFactorState::NotEnabled => 'It has no second factor: whoever reads its mail can set that password.',
            SecondFactorState::Enabled => 'Its second factor was kept, and setting the password asks for its code. If '
                . 'its owner did not enrol it, or cannot give a code, run identity:second-factor:reset.',
            SecondFactorState::Locked => 'Its second factor was kept and is locked after too many wrong codes, so its '
                . 'owner cannot set the password until it is reset: identity:second-factor:reset with '
                . '--confirm-locked.',
        });

        return Command::SUCCESS;
    }

    private function hashOfAValueNobodyKeeps(): HashedPassword
    {
        return HashedPassword::fromHash($this->passwordHasher->hash(\bin2hex(\random_bytes(self::RANDOM_BYTES))));
    }

    /**
     * @return array{int, string} the exit code, and what is said
     */
    private function whyNot(Throwable $throwable): array
    {
        return match (true) {
            $throwable instanceof DomainException => [
                Command::INVALID,
                \sprintf('Nothing was changed: %s', ThrowableSummary::of($throwable)),
            ],
            LostConnection::leftTheOutcomeUnknown($throwable) => [
                Command::FAILURE,
                'The connection to the database was lost and the account may be secured. Run it again.',
            ],
            default => [
                Command::FAILURE,
                \sprintf('It failed and nothing was changed: %s', ThrowableSummary::of($throwable)),
            ],
        };
    }
}
